<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\OrganizationProfile;
use App\Entity\User;
use App\Enum\StructureType;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Formulaire de demande de compte structure (/structure/register, ADR-0044) : envoi,
 * validation (D8 : type obligatoire), renvoi après un refus (D5), conversion d'un
 * artiste (D7 : avertissement et case obligatoire), et bouton « Je suis finalement
 * artiste » (D5).
 *
 * Comptes utilisés (helpers d'AbstractE2ETestCase) :
 *   - inscription « Structure » (valeur technique 'organisation'), sans rôle :
 *     createPendingOrganisationUser($email, 'to_send' | 'pending' | 'rejected') ;
 *   - artiste : createArtistUser() ; admin : createAdminUser().
 * La connexion passe par loginAs() : ce fichier teste le formulaire, pas la
 * redirection après connexion (StructureSignupTest).
 *
 * Conventions des E2E (spécification, section 7) : redirections non suivies,
 * emails propres à chaque test (préfixe « demande- »), jetons CSRF lus dans le HTML
 * rendu. Après une requête HTTP, les comptes et profils sont relus en base
 * (reloadUser()) : le noyau a redémarré et l'EntityManager a été vidé.
 *
 * Champs du formulaire (StructureApplicationData::fromRequest()) : name,
 * structureType, contactEmail, siret, description, websiteUrl, location et la case
 * conversionConsent (valeur "1"). Jeton : champ _token, identifiant 'structure_register'.
 */
class StructureApplicationTest extends AbstractE2ETestCase
{
    /** Formulaire de demande, et cible des envois. */
    private const string FORM_URL = '/structure/register';

    /** « Je suis finalement artiste » (POST seulement). */
    private const string BECOME_ARTIST_URL = '/structure/finalement-artiste';

    /** Jeton du formulaire de demande (le bloc « Je suis finalement artiste » a le sien). */
    private const string FORM_TOKEN_SELECTOR = '#structure-form input[name="_token"]';

    /** Jeton du bouton « Je suis finalement artiste ». */
    private const string BECOME_ARTIST_TOKEN_SELECTOR = 'form[action$="/finalement-artiste"] input[name="_token"]';

    protected function setUp(): void
    {
        parent::setUp();

        // Comme les autres E2E : base vidée avant chaque test (emails uniques en plus).
        $this->purgeDatabase();
    }

    // ═════════════════════════════════════════════════════════════════════
    // Validation du formulaire
    // ═════════════════════════════════════════════════════════════════════

    /**
     * D8 : le type de structure est obligatoire. Sans type, la page est réaffichée en
     * 422 avec le message et la saisie (rien n'est perdu), et aucun profil n'est créé.
     * Un type hors liste (formulaire trafiqué) a son propre message.
     */
    public function testEnvoiSansTypeAfficheUneErreur(): void
    {
        $email = 'demande-sans-type@test.fr';
        $this->loginAs($this->createPendingOrganisationUser($email));
        $token = $this->openForm();

        // 1. Aucun type : champ absent du POST (null), puis valeur vide (''), ce
        //    qu'envoie un navigateur quand l'option « Choisissez un type » reste choisie.
        foreach ([null, ''] as $missingType) {
            $crawler = $this->submitForm($token, [
                'name'          => 'Collectif Sans Type',
                'structureType' => $missingType,
            ]);
            $this->assertResponseStatusCodeSame(422);
            $this->assertSelectorTextContains('.reg-errors', 'Choisissez le type de votre structure.');
            // La saisie est réaffichée : nom, email de contact, et l'option vide reste choisie.
            self::assertSame('Collectif Sans Type', $crawler->filter('#field_name')->attr('value'));
            self::assertSame('contact@structure-e2e.fr', $crawler->filter('#field_contact_email')->attr('value'));
            self::assertSame('', $crawler->filter('#field_structure_type option[selected]')->attr('value'));
            self::assertNull($this->reloadUser($email)->getOrganizationProfile(), 'Aucun profil ne doit être créé.');
        }

        // 2. Type inconnu : message dédié, et pas « Choisissez… » en plus.
        $this->submitForm($token, [
            'name'          => 'Collectif Type Inconnu',
            'structureType' => 'inconnu',
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.reg-errors', 'Ce type de structure n\'existe pas.');
        $this->assertSelectorTextNotContains('.reg-errors', 'Choisissez le type de votre structure.');

        // Toujours rien d'enregistré : la demande reste « à envoyer ».
        $user = $this->reloadUser($email);
        self::assertNull($user->getOrganizationProfile());
        self::assertSame('to_send', $user->getStructureRequestStatus());
    }

    /**
     * Envoi valide d'un compte « Structure » : 302 vers la page de demande, profil créé
     * avec le type choisi, demande « en attente », rôles toujours vides (rien ne change
     * avant la décision de l'équipe). La page affiche ensuite « Demande envoyée » avec
     * l'adresse de connexion, à laquelle partira la décision.
     * Avant cela, un envoi avec un jeton CSRF invalide ne crée rien.
     */
    public function testEnvoiEnregistreLeTypeEtPasseEnAttente(): void
    {
        $email = 'demande-envoyee@test.fr';
        $this->loginAs($this->createPendingOrganisationUser($email));
        $token = $this->openForm();

        // Jeton invalide : refusé avant toute lecture de la saisie, rien n'est créé.
        $this->submitForm('jeton-invalide', []);
        $this->assertResponseRedirects(self::FORM_URL);
        self::assertNull($this->reloadUser($email)->getOrganizationProfile(), 'Un jeton invalide ne crée pas de demande.');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--error', 'Token de sécurité invalide.');

        // Envoi valide, avec les champs facultatifs.
        $this->submitForm($token, [
            'name'          => 'Association Les Voix E2E',
            'structureType' => StructureType::Association->value,
            'contactEmail'  => 'contact@lesvoix-e2e.fr',
            'siret'         => '123 456 789 01234',
            'description'   => 'Association de diffusion des arts vivants.',
            'location'      => 'Fort-de-France',
        ]);
        $this->assertResponseRedirects(self::FORM_URL);

        $user    = $this->reloadUser($email);
        $profile = $user->getOrganizationProfile();
        self::assertNotNull($profile, 'L\'envoi crée le profil de la structure.');
        self::assertSame(StructureType::Association, $profile->getStructureType());
        self::assertSame('Association Les Voix E2E', $profile->getName());
        self::assertSame('contact@lesvoix-e2e.fr', $profile->getContactEmail());
        // SIRET enregistré sans les espaces de la saisie.
        self::assertSame('12345678901234', $profile->getSiret());
        self::assertSame('pending', $profile->getStructureApplicationStatus());
        self::assertSame('pending', $user->getStructureRequestStatus());
        self::assertFalse($profile->isStructurePartner());
        // Rien ne change dans les rôles avant la décision, et le marqueur reste posé.
        self::assertSame([], $user->getStoredRoles());
        self::assertNotNull($user->getStructureRequestedAt());

        // Écran « Demande envoyée » : message de succès, adresse de connexion, plus de formulaire.
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash--success', 'Votre demande a bien été envoyée.');
        $this->assertSelectorTextContains('.status-screen--pending .status-screen__title', 'Demande envoyée');
        $this->assertSelectorTextContains('.status-screen--pending', $email);
        $this->assertSelectorNotExists('#structure-form');
    }

    /**
     * URL du site : une adresse sans schéma est complétée par https://, une adresse
     * javascript: est refusée (422, message d'adresse web, rien d'enregistré).
     */
    public function testUrlSansSchemaEstNormaliseeEtJavascriptRefuse(): void
    {
        $email = 'demande-adresse-web@test.fr';
        $this->loginAs($this->createPendingOrganisationUser($email));
        $token = $this->openForm();

        // javascript: d'abord : un envoi réussi rendrait la demande « en attente », et le
        // second envoi serait alors refusé pour cette raison, pas pour l'adresse.
        $this->submitForm($token, ['websiteUrl' => 'javascript:alert(1)']);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains(
            '.reg-errors',
            'L\'adresse du site web ne ressemble pas à une adresse web (exemple : https://www.mastructure.fr).',
        );
        self::assertNull($this->reloadUser($email)->getOrganizationProfile());

        // Sans schéma : https:// est ajouté.
        $this->submitForm($token, ['websiteUrl' => 'www.exemple.fr']);
        $this->assertResponseRedirects(self::FORM_URL);
        self::assertSame('https://www.exemple.fr', $this->reloadProfile($email)->getWebsiteUrl());
    }

    /**
     * Nom de 201 caractères : 422 et message, pas d'erreur 500 (la colonne est un
     * VARCHAR(200)). La limite se compte en caractères : 200 « é » (400 octets) passent.
     */
    public function testNomTropLongAfficheUneErreur(): void
    {
        $email = 'demande-nom-long@test.fr';
        $this->loginAs($this->createPendingOrganisationUser($email));
        $token = $this->openForm();

        $this->submitForm($token, ['name' => str_repeat('é', 201)]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.reg-errors', 'ne peut pas dépasser 200 caractères');
        self::assertNull($this->reloadUser($email)->getOrganizationProfile());

        // Juste à la limite : accepté et enregistré tel quel.
        $this->submitForm($token, ['name' => str_repeat('é', 200)]);
        $this->assertResponseRedirects(self::FORM_URL);
        self::assertSame(200, mb_strlen($this->reloadProfile($email)->getName()));
    }

    /**
     * Saisie qui n'est pas de l'UTF-8 valide (requête fabriquée, octet 0xFF brut) :
     * 422 et message, pas d'erreur 500. Sans le contrôle de StructureApplicationData,
     * PostgreSQL refusait la valeur au flush() (SQLSTATE 22021). La page réaffichée
     * se rend quand même : Twig remplace l'octet illisible à l'affichage.
     */
    public function testSaisieIllisibleAfficheUneErreur(): void
    {
        $email = 'demande-saisie-illisible@test.fr';
        $this->loginAs($this->createPendingOrganisationUser($email));
        $token = $this->openForm();

        $this->submitForm($token, ['name' => "Asso \xFF", 'location' => "Pointe-\xC3"]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.reg-errors', 'Le formulaire contient des caractères non reconnus. Merci de corriger votre saisie.');

        // Rien n'est enregistré : la demande reste « à envoyer ».
        $user = $this->reloadUser($email);
        self::assertNull($user->getOrganizationProfile(), 'Aucun profil ne doit être créé.');
        self::assertSame('to_send', $user->getStructureRequestStatus());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Conversion d'un artiste (D7)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Un artiste voit l'avertissement de conversion et doit cocher la case : sans elle,
     * 422 avec le message de la case et rien d'enregistré ; avec elle, la demande part.
     */
    public function testArtisteDoitCocherLaCaseDeConversion(): void
    {
        $email = 'demande-artiste-case@test.fr';
        $this->loginAs($this->createArtistUser($email));

        $crawler = $this->client->request('GET', self::FORM_URL);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#reg-warning-title', 'Votre compte artiste deviendra un compte structure');
        self::assertCount(1, $crawler->filter('#structure-form input[name="conversionConsent"][value="1"]'));
        $token = $this->getCsrfTokenFromHtml(self::FORM_TOKEN_SELECTOR);

        // Sans la case.
        $this->submitForm($token, []);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains(
            '.reg-errors',
            'Cochez la case pour confirmer que ce compte ne sera plus un compte artiste si votre demande est acceptée.',
        );
        $user = $this->reloadUser($email);
        self::assertNull($user->getOrganizationProfile(), 'Sans la case, rien n\'est enregistré.');
        self::assertNull($user->getStructureRequestStatus());

        // Avec la case.
        $this->submitForm($token, ['conversionConsent' => '1']);
        $this->assertResponseRedirects(self::FORM_URL);
        self::assertSame('pending', $this->reloadProfile($email)->getStructureApplicationStatus());
        self::assertSame('pending', $this->reloadUser($email)->getStructureRequestStatus());
    }

    /**
     * État C : après l'envoi de sa demande, l'artiste le reste jusqu'à la validation
     * (rôles inchangés, Mon atelier ouvert), et l'écran « Demande envoyée » le lui dit.
     */
    public function testArtisteQuiCandidateResteArtiste(): void
    {
        $email = 'demande-artiste-reste@test.fr';
        $this->loginAs($this->createArtistUser($email));
        $token = $this->openForm();

        $this->submitForm($token, ['conversionConsent' => '1']);
        $this->assertResponseRedirects(self::FORM_URL);

        $user = $this->reloadUser($email);
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles(), 'L\'artiste garde ROLE_ARTIST jusqu\'à la validation.');
        self::assertSame('pending', $user->getStructureRequestStatus());

        // Mon atelier reste ouvert (AtelierVoter : ROLE_ARTIST).
        $this->client->request('GET', '/atelier');
        $this->assertResponseIsSuccessful();

        // Écran « Demande envoyée », avec la phrase réservée aux artistes.
        $this->client->request('GET', self::FORM_URL);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.status-screen--pending .status-screen__title', 'Demande envoyée');
        $this->assertSelectorTextContains('.status-screen--pending', 'votre compte reste un compte artiste');
    }

    /**
     * Abonnement en cours (choix par défaut d'ADR-0044, question 1) : la validation ne
     * le résilie pas, l'avertissement le dit et donne le lien de gestion. Sans
     * abonnement, ce paragraphe n'apparaît pas. Un admin n'a ni avertissement ni case
     * (il garde ses rôles stockés à la validation), et son envoi sans la case passe.
     */
    public function testAvertissementDeConversionSignaleLAbonnementActif(): void
    {
        // 1. Artiste abonné.
        $subscriber = $this->createArtistUser('demande-artiste-abonne@test.fr');
        $this->createActiveSubscription($subscriber);
        $this->loginAs($subscriber);
        $crawler = $this->client->request('GET', self::FORM_URL);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.reg-warning', 'ne s\'arrête pas automatiquement');
        self::assertCount(1, $crawler->filter('.reg-warning a[href="/subscription/manage"]'));

        // 2. Artiste sans abonnement : avertissement, mais pas ce paragraphe.
        //    Chaque compte a son propre navigateur (restart()) : loginUser() écrit dans la
        //    session du premier cookie du navigateur, qui n'est plus la session envoyée
        //    une fois qu'une connexion l'a renouvelée (Security::login(), formulaire).
        $this->client->restart();
        $this->loginAs($this->createArtistUser('demande-artiste-sans-abonnement@test.fr'));
        $crawler = $this->client->request('GET', self::FORM_URL);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.reg-warning');
        $this->assertSelectorTextNotContains('.reg-warning', 'ne s\'arrête pas automatiquement');
        self::assertCount(0, $crawler->filter('.reg-warning a[href="/subscription/manage"]'));

        // 3. Admin : ni avertissement ni case, et l'envoi sans la case est accepté.
        $adminEmail = 'demande-admin@test.fr';
        $this->client->restart();
        $this->loginAs($this->createAdminUser($adminEmail));
        $crawler = $this->client->request('GET', self::FORM_URL);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('.reg-warning');
        self::assertCount(0, $crawler->filter('input[name="conversionConsent"]'));
        $token = $this->getCsrfTokenFromHtml(self::FORM_TOKEN_SELECTOR);

        $this->submitForm($token, []);
        $this->assertResponseRedirects(self::FORM_URL);
        $admin = $this->reloadUser($adminEmail);
        self::assertSame('pending', $admin->getStructureRequestStatus());
        self::assertSame(['ROLE_ADMIN'], $admin->getStoredRoles(), 'L\'envoi ne change pas les rôles de l\'admin.');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Demande en cours d'examen, refus et renvoi (D5)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Une demande en cours d'examen ne se modifie pas. Cas réel : formulaire ouvert
     * dans un onglet, demande envoyée depuis un autre, puis envoi du premier onglet
     * avec un jeton CSRF encore valide. Réponse : 302 et message « déjà en cours
     * d'examen », profil inchangé (nom, type, date d'envoi).
     */
    public function testEnvoiPendantLExamenEstRefuse(): void
    {
        $email = 'demande-pendant-examen@test.fr';
        $user  = $this->createPendingOrganisationUser($email);
        $this->loginAs($user);

        // Onglet 1 : formulaire ouvert pendant que la demande est encore « à envoyer ».
        $token = $this->openForm();

        // Onglet 2 : la demande part (nom « Structure candidate E2E », type Association).
        $this->createApplication($user);
        $before = $this->reloadProfile($email);
        self::assertSame('pending', $before->getStructureApplicationStatus(), 'Précondition : demande en cours d\'examen.');
        $sentAt = $before->getStructureApplicationAt()?->format('Y-m-d H:i:s');

        // Onglet 1 : envoi d'une autre version, jeton valide.
        $this->submitForm($token, [
            'name'          => 'Nom changé pendant l\'examen',
            'structureType' => StructureType::Gallery->value,
        ]);
        $this->assertResponseRedirects(self::FORM_URL);

        // Le message est un « info » (et pas l'erreur de jeton) ; l'écran reste « Demande envoyée ».
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--info', 'Votre demande est déjà en cours d\'examen.');
        $this->assertSelectorNotExists('.flash--error');
        $this->assertSelectorTextContains('.status-screen--pending .status-screen__title', 'Demande envoyée');

        // Profil inchangé.
        $after = $this->reloadProfile($email);
        self::assertSame('Structure candidate E2E', $after->getName());
        self::assertSame(StructureType::Association, $after->getStructureType());
        self::assertSame($sentAt, $after->getStructureApplicationAt()?->format('Y-m-d H:i:s'));
        self::assertSame('pending', $after->getStructureApplicationStatus());
    }

    /**
     * Après un refus : écran « Demande refusée », lien « Corriger et renvoyer ma
     * demande », formulaire prérempli et bouton « Renvoyer ma demande ». Le renvoi
     * corrigé efface le refus et repasse la demande « en attente », avec une nouvelle
     * date d'envoi.
     */
    public function testRenvoiApresRefusRepasseEnAttente(): void
    {
        $email = 'demande-refusee-renvoi@test.fr';
        $this->loginAs($this->createPendingOrganisationUser($email, 'rejected'));
        $sentBefore = $this->reloadProfile($email)->getStructureApplicationAt();
        self::assertNotNull($sentBefore);

        $crawler = $this->client->request('GET', self::FORM_URL);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.status-screen--rejected .status-screen__title', 'Demande refusée');
        $this->assertSelectorTextContains('a[href="#structure-form"]', 'Corriger et renvoyer ma demande');
        // Formulaire prérempli depuis la demande refusée (createApplication()).
        self::assertSame('Structure candidate E2E', $crawler->filter('#field_name')->attr('value'));
        self::assertSame('contact.' . $email, $crawler->filter('#field_contact_email')->attr('value'));
        self::assertSame(
            StructureType::Association->value,
            $crawler->filter('#field_structure_type option[selected]')->attr('value'),
        );
        $this->assertSelectorTextContains('#structure-form button[type="submit"]', 'Renvoyer ma demande');
        $token = $this->getCsrfTokenFromHtml(self::FORM_TOKEN_SELECTOR);

        // Renvoi corrigé.
        $this->submitForm($token, [
            'name'          => 'Structure corrigée E2E',
            'structureType' => StructureType::Gallery->value,
            'contactEmail'  => 'contact@corrigee-e2e.fr',
        ]);
        $this->assertResponseRedirects(self::FORM_URL);

        $profile = $this->reloadProfile($email);
        self::assertNull($profile->getStructureRejectedAt(), 'Le renvoi efface le refus.');
        self::assertNotNull($profile->getStructureApplicationAt());
        self::assertGreaterThan($sentBefore, $profile->getStructureApplicationAt(), 'Le renvoi porte une nouvelle date.');
        self::assertSame('pending', $profile->getStructureApplicationStatus());
        self::assertSame('Structure corrigée E2E', $profile->getName());
        self::assertSame(StructureType::Gallery, $profile->getStructureType());
        self::assertSame('pending', $this->reloadUser($email)->getStructureRequestStatus());
    }

    // ═════════════════════════════════════════════════════════════════════
    // « Je suis finalement artiste » (D5)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Après un refus, un compte sans rôle passe en compte artiste : ROLE_ARTIST,
     * marqueur et dates de demande effacés, puis l'étape 2 de l'onboarding. La session
     * reste ouverte (Security::login() après le changement de rôles) : l'étape 2
     * s'affiche sans renvoi vers /login, avec le message de succès.
     * Si l'onboarding est déjà fait, la suite est le tableau de bord.
     */
    public function testJeSuisFinalementArtisteDonneLeRoleArtisteEtResteConnecte(): void
    {
        $email = 'demande-refusee-artiste@test.fr';
        $this->loginAs($this->createPendingOrganisationUser($email, 'rejected'));

        $this->client->request('GET', self::FORM_URL);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#reg-become-artist-title', 'Vous êtes artiste et non une structure ?');
        $token = $this->getCsrfTokenFromHtml(self::BECOME_ARTIST_TOKEN_SELECTOR);
        self::assertNotSame('', $token, 'Le bloc « Je suis finalement artiste » doit être affiché.');

        $this->client->request('POST', self::BECOME_ARTIST_URL, ['_token' => $token]);
        $this->assertResponseRedirects('/onboarding/etape-2');

        $user = $this->reloadUser($email);
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        self::assertNull($user->getStructureRequestedAt());
        self::assertNull($user->getStructureRequestStatus());
        // Le profil reste en base, mais sans demande : dates d'envoi et de refus effacées.
        $profile = $user->getOrganizationProfile();
        self::assertNotNull($profile);
        self::assertNull($profile->getStructureApplicationAt());
        self::assertNull($profile->getStructureRejectedAt());

        // Toujours connecté, avec les nouveaux rôles : l'étape 2 s'affiche.
        $this->client->request('GET', '/onboarding/etape-2');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash--success', 'Ton compte est maintenant un compte artiste.');

        // Variante (D5) : onboarding déjà fait, la suite est le tableau de bord.
        $doneEmail = 'demande-refusee-onboarding-fait@test.fr';
        $done      = $this->createPendingOrganisationUser($doneEmail, 'rejected');
        $done->setOnboardingCompleted(true);
        $this->em->flush();
        // Autre navigateur : Security::login() a changé l'identifiant de session, et
        // loginUser() écrirait dans l'ancienne session (premier cookie du navigateur).
        $this->client->restart();
        $this->loginAs($done);

        $this->client->request('GET', self::FORM_URL);
        $token = $this->getCsrfTokenFromHtml(self::BECOME_ARTIST_TOKEN_SELECTOR);
        $this->client->request('POST', self::BECOME_ARTIST_URL, ['_token' => $token]);
        $this->assertResponseRedirects('/dashboard');
        self::assertSame(['ROLE_ARTIST'], $this->reloadUser($doneEmail)->getStoredRoles());

        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
    }

    /**
     * Même bouton pour un compte inscrit comme « Structure » qui n'a pas encore envoyé
     * sa demande (choix à confirmer d'ADR-0044 : sinon il serait renvoyé vers le
     * formulaire à chaque connexion). Avant cela, un jeton CSRF invalide ne change rien.
     */
    public function testJeSuisFinalementArtisteDepuisUneInscriptionOrganisation(): void
    {
        $email = 'demande-a-envoyer-artiste@test.fr';
        $this->loginAs($this->createPendingOrganisationUser($email));

        $this->client->request('GET', self::FORM_URL);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#reg-become-artist-title', 'Vous avez choisi « Structure » par erreur ?');
        $token = $this->getCsrfTokenFromHtml(self::BECOME_ARTIST_TOKEN_SELECTOR);
        self::assertNotSame('', $token, 'Le bloc « Je suis finalement artiste » doit être affiché.');

        // Jeton invalide : retour au formulaire, rien ne change.
        $this->client->request('POST', self::BECOME_ARTIST_URL, ['_token' => 'jeton-invalide']);
        $this->assertResponseRedirects(self::FORM_URL);
        $user = $this->reloadUser($email);
        self::assertSame([], $user->getStoredRoles(), 'Un jeton invalide ne donne pas ROLE_ARTIST.');
        self::assertSame('to_send', $user->getStructureRequestStatus());

        // Jeton valide.
        $this->client->request('POST', self::BECOME_ARTIST_URL, ['_token' => $token]);
        $this->assertResponseRedirects('/onboarding/etape-2');

        $user = $this->reloadUser($email);
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        self::assertNull($user->getStructureRequestedAt());
        self::assertNull($user->getStructureRequestStatus());
        self::assertNull($user->getOrganizationProfile(), 'Aucun profil de structure n\'est créé.');

        $this->client->request('GET', '/onboarding/etape-2');
        $this->assertResponseIsSuccessful();
    }

    /**
     * Refusé (403) pendant l'examen de la demande, y compris avec un jeton valide (le
     * voter passe avant le jeton) ; refusé aussi à un artiste. Rien ne change.
     */
    public function testJeSuisFinalementArtisteRefusePendantLExamen(): void
    {
        // 1. Demande en cours d'examen, sans jeton.
        $pendingEmail = 'demande-examen-sans-jeton@test.fr';
        $this->loginAs($this->createPendingOrganisationUser($pendingEmail, 'pending'));
        $this->client->request('POST', self::BECOME_ARTIST_URL);
        $this->assertResponseStatusCodeSame(403);
        $user = $this->reloadUser($pendingEmail);
        self::assertSame([], $user->getStoredRoles());
        self::assertSame('pending', $user->getStructureRequestStatus());

        // 2. Jeton valide, lu sur la page du même compte quand la demande était encore
        //    « à envoyer », puis demande envoyée depuis un autre onglet.
        $staleEmail = 'demande-examen-jeton-valide@test.fr';
        $staleUser  = $this->createPendingOrganisationUser($staleEmail);
        // Autre navigateur pour chaque compte (voir testAvertissementDeConversionSignaleLAbonnementActif()).
        $this->client->restart();
        $this->loginAs($staleUser);
        $this->client->request('GET', self::FORM_URL);
        $token = $this->getCsrfTokenFromHtml(self::BECOME_ARTIST_TOKEN_SELECTOR);
        self::assertNotSame('', $token, 'Précondition : bouton affiché tant que la demande est à envoyer.');
        $this->createApplication($staleUser);

        $this->client->request('POST', self::BECOME_ARTIST_URL, ['_token' => $token]);
        $this->assertResponseStatusCodeSame(403);
        $user = $this->reloadUser($staleEmail);
        self::assertSame([], $user->getStoredRoles());
        self::assertSame('pending', $user->getStructureRequestStatus());
        self::assertNotNull($user->getStructureRequestedAt(), 'La demande n\'est pas abandonnée.');

        // 3. Artiste : il l'est déjà, le bouton ne le concerne pas.
        $artistEmail = 'demande-examen-artiste@test.fr';
        $this->client->restart();
        $this->loginAs($this->createArtistUser($artistEmail));
        // Preuve que l'artiste est bien le compte connecté : Mon atelier lui est ouvert
        // (le compte précédent, sans ROLE_ARTIST, serait refusé, et recevrait aussi 403 ici).
        $this->client->request('GET', '/atelier');
        $this->assertResponseIsSuccessful();
        $this->client->request('POST', self::BECOME_ARTIST_URL);
        $this->assertResponseStatusCodeSame(403);
        self::assertSame(['ROLE_ARTIST'], $this->reloadUser($artistEmail)->getStoredRoles());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Helpers
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Ouvre le formulaire de demande (le compte doit être connecté et ne pas avoir de
     * demande en cours d'examen) et renvoie son jeton CSRF.
     */
    private function openForm(): string
    {
        $this->client->request('GET', self::FORM_URL);
        $this->assertResponseIsSuccessful();
        $token = $this->getCsrfTokenFromHtml(self::FORM_TOKEN_SELECTOR);
        self::assertNotSame('', $token, 'Le formulaire de demande doit être affiché.');

        return $token;
    }

    /**
     * Envoie le formulaire de demande. Valeurs par défaut : une demande valide
     * (nom, type Association, email de contact). $fields remplace ces valeurs ; une
     * valeur null retire le champ de l'envoi (champ absent du POST).
     *
     * @param array<string, string|null> $fields
     *
     * @return Crawler page rendue (422) ou vide (302)
     */
    private function submitForm(string $token, array $fields): Crawler
    {
        $data = array_merge([
            'name'          => 'Structure E2E',
            'structureType' => StructureType::Association->value,
            'contactEmail'  => 'contact@structure-e2e.fr',
        ], $fields, ['_token' => $token]);

        return $this->client->request('POST', self::FORM_URL, array_filter(
            $data,
            static fn (?string $value): bool => $value !== null,
        ));
    }

    /** Compte relu en base (identity map vidée : les requêtes HTTP l'ont modifié). */
    private function reloadUser(string $email): User
    {
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user, sprintf('Le compte %s doit exister.', $email));

        return $user;
    }

    /** Profil d'organisation du compte, relu en base ; il doit exister. */
    private function reloadProfile(string $email): OrganizationProfile
    {
        $profile = $this->reloadUser($email)->getOrganizationProfile();
        self::assertNotNull($profile, sprintf('Le compte %s doit avoir un profil de structure.', $email));

        return $profile;
    }
}
