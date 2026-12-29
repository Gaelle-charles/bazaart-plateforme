<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\ArtistProfile;
use App\Entity\Course;
use App\Entity\CourseEnrollment;
use App\Entity\OrganizationProfile;
use App\Entity\User;
use App\Enum\CourseEventMode;
use App\Enum\CourseType;
use App\Enum\EnrollmentStatus;
use App\Enum\StructureType;
use App\Security\AtelierAccessDeniedHandler;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Ce que voient et peuvent faire les comptes structure, une fois connectés (ADR-0046) :
 *   - D6 : une structure validée et une demande de compte structure n'ont ni matching,
 *     ni onboarding artiste, ni profil artiste, ni « Mon atelier » ; l'accueil, le
 *     tableau de bord et la barre de navigation leur montrent leur espace ou l'état de
 *     leur demande à la place ;
 *   - D3 : le tableau de bord d'une demande affiche son état (à envoyer, en cours
 *     d'examen, refusée) ;
 *   - D7 : un artiste voit le lien discret « Vous représentez une structure ? » ;
 *   - pages du profil de la structure (réservées aux structures validées, données
 *     validées comme la demande), export et effacement RGPD, annuaire des artistes.
 *
 * Les quatre états de compte de la spécification :
 *   - A : artiste (ROLE_ARTIST) ;
 *   - B : demande de compte structure sans rôle, 'to_send', 'pending' ou 'rejected'
 *     (createPendingOrganisationUser()) ;
 *   - C : artiste qui demande un compte structure (createApplication() sur un artiste) ;
 *   - D : structure validée, ROLE_STRUCTURE sans ROLE_ARTIST (createStructureUser()).
 *
 * Conventions des E2E (spécification, section 7) : redirections non suivies (le test
 * suit lui-même celles dont il lit la page), emails propres à chaque test (préfixe
 * « experience- »), jetons CSRF lus dans le HTML rendu, comptes relus en base après une
 * requête HTTP. Plusieurs comptes dans un test : « autre navigateur » (switchTo(),
 * qui appelle $this->client->restart() avant loginAs()).
 *
 * Messages flash : les pages de l'espace connecté (base_dashboard.html.twig : tableau
 * de bord, espace structure, notifications) les affichent en .sd-flash--info, les
 * autres (base_app.html.twig : formulaire de demande, profil de la structure) en
 * .flash--info et .flash--success.
 */
class StructureExperienceTest extends AbstractE2ETestCase
{
    /** Mot de passe des comptes créés par les helpers (sauf l'admin). */
    private const string PASSWORD = 'TestPass12!';

    /** Formulaire de demande de compte structure (StructureController::register()). */
    private const string STRUCTURE_REGISTER_URL = '/structure/register';

    /** Espace d'une structure validée (StructureController::dashboard()). */
    private const string STRUCTURE_DASHBOARD_URL = '/structure/dashboard';

    /** Tableau de bord commun (DashboardController::index()). */
    private const string DASHBOARD_URL = '/dashboard';

    /** Pages du profil de la structure (OrganizationProfileController). */
    private const string ORG_PROFILE_URL = '/profile/organization';
    private const string ORG_PROFILE_EDIT_URL = '/profile/organization/edit';

    /** Pages du profil artiste (ArtistProfileController). */
    private const string ARTIST_PROFILE_URL = '/profile/artist';
    private const string ARTIST_PROFILE_EDIT_URL = '/profile/artist/edit';

    /** Refus du formulaire de matching (MatchingFormController::denyStructureAccounts()). */
    private const string MATCHING_DENIED = 'Ce compte est un compte structure : les opportunités recommandées sont réservées aux comptes artistes.';

    /** Refus de l'onboarding artiste (OnboardingController::denyStructureAccounts()). */
    private const string ONBOARDING_DENIED = 'Ce compte est un compte structure : le profil artiste et les opportunités recommandées sont réservés aux comptes artistes.';

    /** Refus du profil artiste (ArtistProfileController::denyStructureAccounts()). */
    private const string ARTIST_PROFILE_DENIED = 'Ce compte est un compte structure : le profil artiste est réservé aux comptes artistes.';

    /** Renvoi d'une demande vers son formulaire (OrganizationProfileController). */
    private const string ORG_PROFILE_REDIRECTED = 'Le profil de votre structure se complète et se corrige depuis votre demande de compte structure.';

    /** Message d'erreur d'une adresse web refusée (StructureApplicationData::validate()). */
    private const string WEBSITE_URL_ERROR = 'L\'adresse du site web ne ressemble pas à une adresse web (exemple : https://www.mastructure.fr).';

    /** Message d'erreur d'un logo refusé (OrganizationProfileService::saveProfile()). */
    private const string LOGO_ERROR = 'Le logo doit être une image JPEG, PNG ou WebP de 5 Mo au plus.';

    /** Adresse de la visio de l'événement de testStructureVoitSesInscriptionsEtPeutAnnuler(). */
    private const string VISIO_URL = 'https://visio.example.test/salle';

    protected function setUp(): void
    {
        parent::setUp();

        // Comme les autres E2E du dépôt : base vidée avant chaque test (emails uniques en plus).
        $this->purgeDatabase();
    }

    // ═════════════════════════════════════════════════════════════════════
    // Accueil (D6)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Demande de compte structure, dans ses trois états : l'accueil s'affiche (200) avec
     * le bloc « Votre demande de compte structure » et son lien vers le formulaire, à
     * la place du formulaire de matching (qui donnerait ROLE_ARTIST). Ni le formulaire
     * ni son script ne sont présents. Témoin : un membre sans rôle a bien les deux.
     */
    public function testAccueilCompteEnAttenteSansFormulaireMatching(): void
    {
        // Bouton du bloc selon l'état de la demande (vitrine/_structure_home.html.twig).
        $mainButtons = [
            'to_send'  => 'Remplir ma demande',
            'pending'  => 'Voir ma demande',
            'rejected' => 'Corriger et renvoyer ma demande',
        ];

        foreach ($mainButtons as $status => $mainButton) {
            $account = $this->createPendingOrganisationUser(sprintf('experience-accueil-%s@test.fr', $status), $status);
            $this->switchTo($account);

            $crawler = $this->client->request('GET', '/');
            $this->assertResponseIsSuccessful(sprintf('Accueil d\'une demande « %s ».', $status));

            $section = $crawler->filter('#swipe-section');
            self::assertCount(1, $section);
            self::assertStringContainsString('Votre demande de compte structure', $section->text());
            $requestLinks = $section->filter(sprintf('a[href="%s"]', self::STRUCTURE_REGISTER_URL));
            self::assertGreaterThan(0, $requestLinks->count(), sprintf('Demande « %s » : lien vers le formulaire.', $status));
            self::assertSame($mainButton, trim($requestLinks->first()->text()));

            // Ni formulaire de matching, ni son script.
            self::assertCount(0, $crawler->filter('#matching-form-wrap'), sprintf('Demande « %s » : pas de formulaire de matching.', $status));
            self::assertCount(0, $crawler->filter('script[src*="matching-form.js"]'));

            // Bouton principal du haut de page : la demande, pas « Voir mon matching ».
            self::assertSame('Ma demande structure', trim($crawler->filter('.hm-hero a.pill--solid')->text()));
        }

        // Témoin : un membre sans rôle (droit au matching) voit le formulaire et son script.
        $this->switchTo($this->createRegularUser('experience-accueil-membre@test.fr'));
        $crawler = $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#matching-form-wrap'));
        self::assertCount(1, $crawler->filter('script[src*="matching-form.js"]'));
    }

    /**
     * Structure validée : l'accueil montre « Votre espace structure » avec « Publier une
     * offre » et « Mon espace structure », le bouton du haut de page mène à son espace,
     * et la tuile du matching devient « Les opportunités » (catalogue).
     */
    public function testAccueilStructureValideeAfficheLeBlocStructure(): void
    {
        $this->loginAs($this->createStructureUser('experience-accueil-structure@test.fr', 'Galerie Accueil E2E'));

        $crawler = $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();

        $section = $crawler->filter('#swipe-section');
        self::assertCount(1, $section);
        self::assertStringContainsString('Votre espace structure', $section->text());
        self::assertSame('Publier une offre', trim($section->filter('a[href="/resources/submit"]')->text()));
        self::assertSame('Mon espace structure', trim($section->filter(sprintf('a[href="%s"]', self::STRUCTURE_DASHBOARD_URL))->text()));
        self::assertCount(0, $crawler->filter('#matching-form-wrap'));
        self::assertCount(0, $crawler->filter('script[src*="matching-form.js"]'));

        // Bouton principal du haut de page.
        $heroButton = $crawler->filter('.hm-hero a.pill--solid');
        self::assertSame('Mon espace structure', trim($heroButton->text()));
        self::assertSame(self::STRUCTURE_DASHBOARD_URL, $heroButton->attr('href'));

        // Tuile « Les opportunités » vers le catalogue, à la place de « Ton matching ».
        $tile = $crawler->filter('a.tile[data-space="opportunites"]');
        self::assertCount(1, $tile);
        self::assertStringContainsString('Les opportunités', $tile->text());
        self::assertStringNotContainsString('Ton matching', $tile->text());
        self::assertSame('/resources', $tile->attr('href'));
    }

    // ═════════════════════════════════════════════════════════════════════
    // Matching et onboarding artiste refusés (D6)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Demande à envoyer (sans rôle) : l'envoi direct du formulaire de matching est refusé
     * AVANT le contrôle CSRF (redirection vers le tableau de bord avec le message, et non
     * vers l'accueil comme pour un jeton invalide). Le compte n'obtient ni ROLE_ARTIST ni
     * profil artiste. L'enregistrement d'une étape en XHR reçoit un 403 JSON.
     * Une structure validée est refusée de la même façon.
     */
    public function testMatchingRefusePourUnCompteEnAttente(): void
    {
        $email = 'experience-matching-a-envoyer@test.fr';
        $this->loginAs($this->createPendingOrganisationUser($email));

        // Formulaire complet, sans jeton : la garde répond avant le CSRF.
        $this->client->request('POST', '/matching/form', $this->matchingFormFields());
        $this->assertResponseRedirects(self::DASHBOARD_URL);

        $user = $this->reloadUser($email);
        self::assertSame([], $user->getStoredRoles(), 'Le matching ne donne pas ROLE_ARTIST à une demande de compte structure.');
        self::assertNull($user->getArtistProfile());
        self::assertNull($this->em->getRepository(ArtistProfile::class)->findOneBy(['user' => $user]));

        // Le message s'affiche sur le tableau de bord.
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.sd-flash--info', self::MATCHING_DENIED);

        // Étape enregistrée par matching-form.js (XHR) : 403 JSON, même message.
        $this->client->xmlHttpRequest('POST', '/matching/step', ['step' => '1']);
        $this->assertMatchingJsonRefusal();

        // Structure validée : mêmes refus, rôles inchangés.
        $structureEmail = 'experience-matching-structure@test.fr';
        $this->switchTo($this->createStructureUser($structureEmail));
        $this->client->request('POST', '/matching/form', $this->matchingFormFields());
        $this->assertResponseRedirects(self::DASHBOARD_URL);
        $this->client->xmlHttpRequest('POST', '/matching/step', ['step' => '1']);
        $this->assertMatchingJsonRefusal();

        $structure = $this->reloadUser($structureEmail);
        self::assertSame(['ROLE_STRUCTURE'], $structure->getStoredRoles());
        self::assertNull($structure->getArtistProfile());
    }

    /**
     * Onboarding artiste (/onboarding/etape-1 à 4), qui crée le profil artiste et donne
     * ROLE_ARTIST : refusé à une structure validée, puis à une demande en cours
     * d'examen. GET et POST renvoient au tableau de bord avec le message ; les rôles ne
     * changent pas et aucun profil artiste n'est créé.
     */
    public function testOnboardingRefusePourUneStructure(): void
    {
        $accounts = [
            [$this->createStructureUser('experience-onboarding-structure@test.fr'), ['ROLE_STRUCTURE']],
            [$this->createPendingOrganisationUser('experience-onboarding-en-attente@test.fr', 'pending'), []],
        ];

        foreach ($accounts as [$account, $expectedRoles]) {
            $email = $account->getEmail();
            $this->switchTo($account);

            $this->client->request('GET', '/onboarding/etape-2');
            $this->assertResponseRedirects(self::DASHBOARD_URL, null, sprintf('%s : GET étape 2.', $email));

            // POST avec les champs de l'étape 2 : la garde répond avant le CSRF.
            $this->client->request('POST', '/onboarding/etape-2', [
                'display_name' => 'Nom Artiste Pirate',
                'location'     => 'Paris, France',
                '_token'       => 'jeton-invente',
            ]);
            $this->assertResponseRedirects(self::DASHBOARD_URL, null, sprintf('%s : POST étape 2.', $email));

            foreach (['/onboarding/etape-1', '/onboarding/etape-3', '/onboarding/etape-4'] as $step) {
                $this->client->request('GET', $step);
                $this->assertResponseRedirects(self::DASHBOARD_URL, null, sprintf('%s : GET %s.', $email, $step));
            }

            // Le message s'affiche sur le tableau de bord.
            $this->client->followRedirect();
            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('.sd-flash--info', self::ONBOARDING_DENIED);

            $user = $this->reloadUser($email);
            self::assertEqualsCanonicalizing($expectedRoles, $user->getStoredRoles(), sprintf('%s : rôles inchangés.', $email));
            self::assertNull($user->getArtistProfile(), sprintf('%s : aucun profil artiste créé.', $email));
        }
    }

    // ═════════════════════════════════════════════════════════════════════
    // Connexion et tableau de bord d'une structure validée (D6)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Connexion par le vrai formulaire d'une structure validée : elle arrive sur son
     * espace structure. Si elle avait demandé une page avant de se connecter, elle y
     * revient (la page mémorisée passe avant l'espace structure).
     */
    public function testStructureValideeArriveSurSonEspaceApresConnexion(): void
    {
        $email = 'experience-connexion-structure@test.fr';
        $this->createStructureUser($email);

        $this->loginThroughForm($email, self::PASSWORD);
        $this->assertResponseRedirects(self::STRUCTURE_DASHBOARD_URL);

        // Autre navigateur : page demandée sans être connecté, puis connexion.
        $this->client->restart();
        $this->client->request('GET', '/notifications');
        $this->assertResponseRedirects('/login');

        $this->loginThroughForm($email, self::PASSWORD);
        $this->assertResponseRedirects('http://localhost/notifications');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
    }

    /**
     * Tableau de bord d'une structure validée qui était artiste (son ancien profil
     * artiste est gardé en base) : la page s'affiche sans redirection, au nom de la
     * structure ; pastille « Structure » seule ; tuile « Mon espace structure » ; aucun
     * outil artiste (profil artiste, « Ce que tu recherches »).
     */
    public function testTableauDeBordDUneStructureValidee(): void
    {
        $structure = $this->createStructureUser('experience-tdb-structure@test.fr', 'Collectif Tableau E2E');
        $this->createArtistProfile($structure, 'Ancien Nom Artiste');
        $this->loginAs($structure);

        $crawler = $this->client->request('GET', self::DASHBOARD_URL);
        $this->assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();

        // Nom de la structure, jamais l'ancien nom d'artiste (ni dans la barre de navigation).
        self::assertStringContainsString('Collectif Tableau E2E', $crawler->filter('.db-hello__title')->text());
        self::assertStringNotContainsString('Ancien Nom Artiste', $content);

        // Pastilles de rôle : « Structure » seule.
        self::assertSame(['Structure'], $this->dashboardPills($crawler));

        // Tuile « Mon espace structure » : publier une offre et ouvrir son espace.
        $tile = $crawler->filter('section[aria-label="Mon espace structure"]');
        self::assertCount(1, $tile);
        self::assertCount(1, $tile->filter('a[href="/resources/submit"]'));
        self::assertCount(1, $tile->filter(sprintf('a[href="%s"]', self::STRUCTURE_DASHBOARD_URL)));

        // Aucun outil artiste.
        self::assertCount(0, $crawler->filter(sprintf('a[href^="%s"]', self::ARTIST_PROFILE_URL)), 'Aucun lien vers le profil artiste.');
        self::assertStringNotContainsString('Mon profil artiste →', $content);
        self::assertStringNotContainsString('Ce que tu recherches', $content);

        // Tuile « Abonnement » en « vous » (ADR-0046, D9).
        $subscription = $crawler->filter('section[aria-label="Abonnement"]')->text();
        self::assertStringContainsString('Vous n\'avez pas encore d\'abonnement', $subscription);
        self::assertStringContainsString('Profitez de tous les avantages', $subscription);
        self::assertStringNotContainsString('Tu n\'as pas', $subscription);
    }

    /**
     * Une structure peut s'inscrire aux événements : son tableau de bord liste
     * l'événement en visio à venir (bouton « Rejoindre → ») et le formulaire
     * d'annulation, qui fonctionne (inscription annulée, message de confirmation).
     */
    public function testStructureVoitSesInscriptionsEtPeutAnnuler(): void
    {
        $structure = $this->createStructureUser('experience-evenement-structure@test.fr');

        // Événement publié, gratuit (aucun prix), en visio, dans 7 jours.
        $event = new Course();
        $event
            ->setSlug('rencontre-visio-structures-e2e')
            ->setTitle('Rencontre visio des structures E2E')
            ->setDescription('Événement de test créé pour les tests E2E automatisés.')
            ->setInstructorName('Équipe Bazaart')
            ->setIsPublished(true)
            ->setPublishedAt(new \DateTime('-1 day'))
            ->setPriceInCents(null)
            ->setType(CourseType::EVENEMENT)
            ->setEventMode(CourseEventMode::VISIO)
            ->setEventStartAt(new \DateTime('+7 days'))
            ->setEventEndAt(new \DateTime('+7 days +2 hours'))
            ->setEventExternalUrl(self::VISIO_URL);
        $this->em->persist($event);

        // Inscription active (statut par défaut) de la structure.
        $enrollment = new CourseEnrollment();
        $enrollment
            ->setUser($structure)
            ->setCourse($event);
        $this->em->persist($enrollment);
        $this->em->flush();
        $enrollmentId = $enrollment->getId();
        self::assertNotNull($enrollmentId);

        $this->loginAs($structure);
        $crawler = $this->client->request('GET', self::DASHBOARD_URL);
        $this->assertResponseIsSuccessful();

        // Bouton « Rejoindre → » vers la visio.
        $join = $crawler->filter(sprintf('a[href="%s"]', self::VISIO_URL));
        self::assertCount(1, $join);
        self::assertSame('Rejoindre →', trim($join->text()));

        // Formulaire d'annulation de CETTE inscription, avec son jeton.
        $cancelForm = $crawler->filter(sprintf('form[action$="/dashboard/inscriptions/%d/annuler"]', $enrollmentId));
        self::assertCount(1, $cancelForm);
        $token = (string) $cancelForm->filter('input[name="_token"]')->attr('value');
        self::assertNotSame('', $token);

        $this->client->request('POST', sprintf('/dashboard/inscriptions/%d/annuler', $enrollmentId), ['_token' => $token]);
        $this->assertResponseRedirects(self::DASHBOARD_URL);

        $this->em->clear();
        $cancelled = $this->em->find(CourseEnrollment::class, $enrollmentId);
        self::assertNotNull($cancelled);
        self::assertSame(EnrollmentStatus::CANCELLED, $cancelled->getStatus());

        // Message de confirmation, et l'événement quitte la liste.
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.sd-flash--success', 'Votre inscription à « Rencontre visio des structures E2E » a bien été annulée.');
        self::assertCount(0, $crawler->filter(sprintf('form[action$="/dashboard/inscriptions/%d/annuler"]', $enrollmentId)));
    }

    // ═════════════════════════════════════════════════════════════════════
    // Mon atelier, profil artiste (D6)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * « Mon atelier » est réservé aux artistes. Une structure validée qui l'ouvre (lien
     * d'un ancien email, page demandée avant la connexion, ancienne page « Mes
     * favoris ») arrive sur son espace structure avec un message, et une demande de
     * compte structure sur son tableau de bord. Les appels JavaScript (XHR) et les
     * envois de formulaire de l'atelier gardent leur 403. Témoin : un artiste ouvre
     * l'atelier.
     */
    public function testStructureRedirigeeDepuisLAtelier(): void
    {
        $email = 'experience-atelier-structure@test.fr';
        $this->createStructureUser($email);

        // Page demandée sans être connecté : connexion, puis retour à cette page.
        $this->client->request('GET', '/atelier');
        $this->assertResponseRedirects('/login');
        $this->loginThroughForm($email, self::PASSWORD);
        $this->assertResponseRedirects('http://localhost/atelier');

        // L'atelier renvoie la structure vers son espace, avec le message.
        $this->client->request('GET', '/atelier');
        $this->assertResponseRedirects(self::STRUCTURE_DASHBOARD_URL);
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('.sd-flash--info', AtelierAccessDeniedHandler::MESSAGE);
        self::assertSame('Mon atelier est réservé aux comptes artistes.', AtelierAccessDeniedHandler::MESSAGE);

        // Ancienne page « Mes favoris » : 301 vers l'atelier, puis l'espace structure.
        $this->client->request('GET', '/resources/favorites');
        $this->assertResponseRedirects('/atelier/candidatures', 301);
        $this->client->followRedirect();
        $this->assertResponseRedirects(self::STRUCTURE_DASHBOARD_URL);

        // Appels JavaScript et formulaires de l'atelier : toujours 403.
        $this->assertAtelierStillForbidden();

        // Demande de compte structure en cours d'examen : renvoyée vers le tableau de bord.
        $this->switchTo($this->createPendingOrganisationUser('experience-atelier-en-attente@test.fr', 'pending'));
        $this->client->request('GET', '/atelier');
        $this->assertResponseRedirects(self::DASHBOARD_URL);
        $this->client->followRedirect();
        $this->assertSelectorTextSame('.sd-flash--info', AtelierAccessDeniedHandler::MESSAGE);
        $this->assertAtelierStillForbidden();

        // Témoin : un artiste ouvre son atelier.
        $this->switchTo($this->createArtistUser('experience-atelier-artiste@test.fr'));
        $this->client->request('GET', '/atelier');
        $this->assertResponseIsSuccessful();
    }

    /**
     * Profil artiste : refusé à une structure validée, puis à une demande en cours
     * d'examen (GET de la fiche, GET et POST du formulaire). Chaque fois : retour au
     * tableau de bord avec le message, aucun profil artiste créé, rôles inchangés. Le
     * POST est refusé avant le contrôle CSRF (un jeton invalide renverrait sinon vers
     * le formulaire). Un compte ROLE_PROJECT seul garde son profil artiste.
     */
    public function testProfilArtisteRefusePourUneStructure(): void
    {
        $accounts = [
            [$this->createStructureUser('experience-profil-artiste-structure@test.fr'), ['ROLE_STRUCTURE']],
            [$this->createPendingOrganisationUser('experience-profil-artiste-en-attente@test.fr', 'pending'), []],
        ];

        foreach ($accounts as [$account, $expectedRoles]) {
            $email = $account->getEmail();
            $this->switchTo($account);

            $this->client->request('GET', self::ARTIST_PROFILE_URL);
            $this->assertResponseRedirects(self::DASHBOARD_URL, null, sprintf('%s : GET de la fiche.', $email));

            $this->client->request('GET', self::ARTIST_PROFILE_EDIT_URL);
            $this->assertResponseRedirects(self::DASHBOARD_URL, null, sprintf('%s : GET du formulaire.', $email));

            $this->client->request('POST', self::ARTIST_PROFILE_EDIT_URL, [
                'displayName' => 'Nom Artiste Pirate',
                '_token'      => 'jeton-invente',
            ]);
            $this->assertResponseRedirects(self::DASHBOARD_URL, null, sprintf('%s : POST du formulaire.', $email));

            $this->client->followRedirect();
            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextSame('.sd-flash--info', self::ARTIST_PROFILE_DENIED);

            $user = $this->reloadUser($email);
            self::assertNull($user->getArtistProfile(), sprintf('%s : aucun profil artiste créé.', $email));
            self::assertNull($this->em->getRepository(ArtistProfile::class)->findOneBy(['displayName' => 'Nom Artiste Pirate']));
            self::assertEqualsCanonicalizing($expectedRoles, $user->getStoredRoles(), sprintf('%s : rôles inchangés.', $email));
        }

        // ROLE_PROJECT seul (pas une structure) : le profil artiste reste ouvert.
        $member = $this->createTestUser('experience-profil-artiste-projet@test.fr', self::PASSWORD, ['ROLE_PROJECT']);
        $this->createArtistProfile($member, 'Membre Projet E2E');
        $this->switchTo($member);
        $this->client->request('GET', self::ARTIST_PROFILE_URL);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Membre Projet E2E');
        $this->client->request('GET', self::ARTIST_PROFILE_EDIT_URL);
        $this->assertResponseIsSuccessful();
    }

    /**
     * Page « Publier une offre » (/resources/submit) d'une structure validée : écrite en
     * « vous », et exacte. ResourceService::createResource() publie directement l'offre
     * d'une structure validée : la page ne parle donc pas d'un examen par l'équipe, et
     * le bouton dit « Publier l'opportunité ».
     */
    public function testPagePublierUneOffreEnVousPourUneStructureValidee(): void
    {
        $this->loginAs($this->createStructureUser('experience-publier-offre@test.fr', 'Structure Publication E2E'));

        $crawler = $this->client->request('GET', '/resources/submit');
        $this->assertResponseIsSuccessful();

        $intro = $crawler->filter('.submit-intro')->text();
        self::assertStringContainsString('Partagez une opportunité avec la communauté Bazaart.', $intro);
        self::assertStringContainsString('publiée dès l\'envoi, au nom de votre structure', $intro);
        self::assertStringNotContainsString('examin', $intro);
        self::assertSame('Publier l\'opportunité', trim($crawler->filter('button.btn-submit')->text()));

        // Plus aucun texte au « tu » sur la page.
        $content = (string) $this->client->getResponse()->getContent();
        foreach (['Partage une', 'Ta soumission', 'Sois précis', 'Coche toutes', 'Laisse vide', 'Décris la ressource'] as $tutoiement) {
            self::assertStringNotContainsString($tutoiement, $content);
        }
    }

    // ═════════════════════════════════════════════════════════════════════
    // Profil de la structure (D6, D8)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Les pages du profil de la structure sont celles d'une structure validée. Une
     * demande (à envoyer, en cours d'examen, refusée) et un artiste sont renvoyés vers
     * le formulaire de demande, avec le message. Un POST pendant l'examen est refusé
     * avant le contrôle CSRF (redirection vers la demande, et non vers le formulaire
     * comme pour un jeton invalide) et ne change rien en base.
     */
    public function testProfilOrganisationRedirigeUneDemandeEnAttente(): void
    {
        $pendingEmail = 'experience-orga-en-attente@test.fr';
        $accounts = [
            $this->createPendingOrganisationUser('experience-orga-a-envoyer@test.fr'),
            $this->createPendingOrganisationUser($pendingEmail, 'pending'),
            $this->createPendingOrganisationUser('experience-orga-refusee@test.fr', 'rejected'),
            $this->createArtistUser('experience-orga-artiste@test.fr'),
        ];

        foreach ($accounts as $account) {
            $email = $account->getEmail();
            $this->switchTo($account);

            $this->client->request('GET', self::ORG_PROFILE_URL);
            $this->assertResponseRedirects(self::STRUCTURE_REGISTER_URL, null, sprintf('%s : fiche.', $email));

            $this->client->request('GET', self::ORG_PROFILE_EDIT_URL);
            $this->assertResponseRedirects(self::STRUCTURE_REGISTER_URL, null, sprintf('%s : formulaire.', $email));

            // Le message s'affiche sur le formulaire de demande.
            $this->client->followRedirect();
            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('.flash--info', self::ORG_PROFILE_REDIRECTED);
        }

        // POST pendant l'examen : refusé, rien ne change.
        $before = $this->organisationSnapshot($pendingEmail);
        $this->switchTo($accounts[1]);
        $this->client->request('POST', self::ORG_PROFILE_EDIT_URL, [
            '_token'        => 'jeton-invente',
            'name'          => 'Nom Pirate',
            'structureType' => StructureType::Gallery->value,
            'contactEmail'  => 'pirate@test.fr',
            'websiteUrl'    => 'https://pirate.example.test',
            'location'      => 'Ailleurs',
        ]);
        $this->assertResponseRedirects(self::STRUCTURE_REGISTER_URL);
        self::assertSame($before, $this->organisationSnapshot($pendingEmail));
    }

    /**
     * Le profil d'une structure validée se modifie avec les règles de la demande :
     *   - adresse web « javascript: » : 422, message, rien d'enregistré ;
     *   - nom vide : 422, message, rien d'enregistré ;
     *   - fichier HTML déguisé en « logo.png » : 422, message, aucun fichier enregistré ;
     *   - saisie valide : enregistrée (type de structure compris), message de succès.
     *
     * Les deux pages disent « structure », jamais « organisation » (choix « Structure »
     * confirmé par Gaëlle le 19/12/2026), et la fiche n'annonce pas une vérification
     * que la validation ne lance pas.
     */
    public function testProfilOrganisationValideLesDonnees(): void
    {
        $email = 'experience-orga-validation@test.fr';
        $this->loginAs($this->createStructureUser($email, 'Structure Validation E2E'));
        $before = $this->organisationSnapshot($email);

        $this->client->request('GET', self::ORG_PROFILE_EDIT_URL);
        $this->assertResponseIsSuccessful();
        $this->assertPageTitleSame('Ma structure — Bazaart');
        $this->assertSelectorTextSame('h1.org-edit-header__title', 'Ma structure');
        $this->assertSelectorTextContains('label[for="org-name"]', 'Nom de la structure');
        $token = $this->getCsrfTokenFromHtml('form[enctype="multipart/form-data"] input[name="_token"]');
        self::assertNotSame('', $token);

        // Saisie valide : on en dérive les envois invalides (un seul champ change).
        $valid = [
            '_token'        => $token,
            'name'          => 'Structure Validation E2E',
            'structureType' => StructureType::Gallery->value,
            'contactEmail'  => 'contact.' . $email,
            'siret'         => '',
            'description'   => 'Galerie de test pour les E2E.',
            'websiteUrl'    => 'https://www.structure-validation-e2e.fr',
            'location'      => 'Fort-de-France',
        ];

        // ── 1. Adresse web javascript: ────────────────────────────────────────
        $this->client->request('POST', self::ORG_PROFILE_EDIT_URL, ['websiteUrl' => 'javascript:alert(1)'] + $valid);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.org-edit-error', self::WEBSITE_URL_ERROR);
        self::assertSame($before, $this->organisationSnapshot($email), 'Adresse refusée : rien n\'est enregistré.');

        // ── 2. Nom vide ───────────────────────────────────────────────────────
        $this->client->request('POST', self::ORG_PROFILE_EDIT_URL, ['name' => ''] + $valid);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('.org-edit-error', 'Le nom de la structure est obligatoire.');
        self::assertSame($before, $this->organisationSnapshot($email), 'Nom vide : rien n\'est enregistré.');

        // ── 3. Fichier HTML nommé logo.png (type lu dans le contenu, pas dans le nom) ──
        $logoDir     = (string) static::getContainer()->getParameter('kernel.project_dir') . '/public/uploads/logos';
        $logosBefore = $this->logoFiles($logoDir);
        $htmlFile    = tempnam(sys_get_temp_dir(), 'bazaart-logo-html-');
        self::assertIsString($htmlFile);
        try {
            file_put_contents($htmlFile, '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>');
            $this->client->request(
                'POST',
                self::ORG_PROFILE_EDIT_URL,
                $valid,
                ['logo' => new UploadedFile($htmlFile, 'logo.png', 'image/png', null, true)],
            );
            $this->assertResponseStatusCodeSame(422);
            $this->assertSelectorTextContains('.org-edit-error', self::LOGO_ERROR);

            $newLogos = array_diff($this->logoFiles($logoDir), $logosBefore);
            // Un fichier enregistré par erreur est effacé avant l'assertion : le test ne
            // laisse rien dans public/.
            array_map('unlink', $newLogos);
            self::assertSame([], array_values($newLogos), 'Aucun fichier logo_* ne doit être enregistré.');
        } finally {
            if (is_file($htmlFile)) {
                unlink($htmlFile);
            }
        }
        self::assertSame($before, $this->organisationSnapshot($email), 'Logo refusé : rien n\'est enregistré.');

        // ── 4. Saisie valide : enregistrée ─────────────────────────────────────
        $this->client->request('POST', self::ORG_PROFILE_EDIT_URL, $valid);
        $this->assertResponseRedirects(self::ORG_PROFILE_URL);
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.flash--success', 'Profil de la structure mis à jour.');
        // Structure validée mais pas « vérifiée » (bouton séparé de /admin/users) : aucune
        // pastille d'attente, seulement le badge « Partenaire Bazaart ».
        $this->assertPageTitleSame('Structure Validation E2E — Ma structure — Bazaart');
        $this->assertSelectorTextContains('.org-hero__actions', 'Partenaire Bazaart');
        $this->assertSelectorTextNotContains('.org-hero__actions', 'En attente de vérification');
        $this->assertSelectorNotExists('.org-badge-verified');

        $profile = $this->reloadProfile($email);
        self::assertSame(StructureType::Gallery, $profile->getStructureType());
        self::assertSame('https://www.structure-validation-e2e.fr', $profile->getWebsiteUrl());
        self::assertSame('Fort-de-France', $profile->getLocation());
        self::assertSame('Galerie de test pour les E2E.', $profile->getDescription());
        self::assertNull($profile->getLogoPath(), 'Aucun logo envoyé : aucun logo enregistré.');
        self::assertTrue($profile->isStructurePartner(), 'La modification ne touche pas à la validation.');
    }

    /**
     * Saisie qui n'est pas de l'UTF-8 valide (requête fabriquée, octet 0xFF brut dans
     * le nom), envoyée avec un vrai logo PNG : 422 et message, pas d'erreur 500, profil
     * inchangé et aucun fichier logo enregistré. Sans le contrôle de
     * StructureApplicationData, PostgreSQL refusait la valeur au flush() (SQLSTATE
     * 22021), après que le nouveau logo avait déjà été déplacé dans uploads/logos.
     */
    public function testProfilOrganisationRefuseUneSaisieIllisible(): void
    {
        $email = 'experience-orga-illisible@test.fr';
        $this->loginAs($this->createStructureUser($email, 'Structure Illisible E2E'));
        $before = $this->organisationSnapshot($email);

        $this->client->request('GET', self::ORG_PROFILE_EDIT_URL);
        $this->assertResponseIsSuccessful();
        $token = $this->getCsrfTokenFromHtml('form[enctype="multipart/form-data"] input[name="_token"]');
        self::assertNotSame('', $token);

        $logoDir     = (string) static::getContainer()->getParameter('kernel.project_dir') . '/public/uploads/logos';
        $logosBefore = $this->logoFiles($logoDir);
        $pngFile     = tempnam(sys_get_temp_dir(), 'bazaart-logo-png-');
        self::assertIsString($pngFile);
        try {
            // Vrai PNG de 1 × 1 pixel : le logo, lui, serait accepté.
            file_put_contents($pngFile, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQI12M4IScHAAK2AQXlhWr1AAAAAElFTkSuQmCC'));
            $this->client->request(
                'POST',
                self::ORG_PROFILE_EDIT_URL,
                [
                    '_token'        => $token,
                    'name'          => "Structure \xFF",
                    'structureType' => StructureType::Association->value,
                    'contactEmail'  => 'contact.' . $email,
                    'description'   => "Description \xFE",
                ],
                ['logo' => new UploadedFile($pngFile, 'logo.png', 'image/png', null, true)],
            );
            $newLogos = array_values(array_diff($this->logoFiles($logoDir), $logosBefore));

            $this->assertResponseStatusCodeSame(422);
            $this->assertSelectorTextContains('.org-edit-error', 'Le formulaire contient des caractères non reconnus. Merci de corriger votre saisie.');
            self::assertSame([], $newLogos, 'Aucun fichier logo_* ne doit être enregistré.');
        } finally {
            // Un fichier enregistré par erreur est effacé même si une assertion échoue :
            // le test ne laisse rien dans public/.
            array_map('unlink', array_diff($this->logoFiles($logoDir), $logosBefore));
            if (is_file($pngFile)) {
                unlink($pngFile);
            }
        }

        self::assertSame($before, $this->organisationSnapshot($email), 'Saisie refusée : rien n\'est enregistré.');
    }

    // ═════════════════════════════════════════════════════════════════════
    // RGPD : export et effacement
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Export des données (/profil/rgpd/export) : le profil de la structure et l'état
     * de la validation pour une structure validée ; pour une demande à envoyer, pas de
     * profil mais la date du choix « Structure » fait à l'inscription.
     */
    public function testExportRgpdContientLaDemandeEtLeProfilDeStructure(): void
    {
        $this->loginAs($this->createStructureUser('experience-rgpd-structure@test.fr', 'Structure Export E2E'));
        $export = $this->downloadExport();

        self::assertIsArray($export['organization_profile']);
        self::assertSame('Structure Export E2E', $export['organization_profile']['name']);
        self::assertTrue($export['organization_profile']['isStructurePartner']);
        self::assertSame(StructureType::Association->label(), $export['organization_profile']['structureType']);
        self::assertNotNull($export['organization_profile']['structureActivatedAt']);

        // Demande à envoyer : aucun profil, mais le choix fait à l'inscription.
        $this->switchTo($this->createPendingOrganisationUser('experience-rgpd-a-envoyer@test.fr'));
        $export = $this->downloadExport();

        self::assertNull($export['organization_profile']);
        self::assertIsArray($export['user']);
        self::assertIsString($export['user']['structureRequestedAt']);
        self::assertNotSame('', $export['user']['structureRequestedAt']);
    }

    /**
     * Effacement du compte (/profil/rgpd/delete-request) d'une structure validée : le
     * compte est anonymisé (la ligne users reste, datée), et le profil de la structure
     * est effacé en place (nom « Compte supprimé » comme tout compte supprimé, ADR-0041 ;
     * SIRET, description et email de contact vidés) ; le statut partenaire est gardé (il
     * date les offres publiées).
     */
    public function testSuppressionDuCompteEffaceLeProfilDeStructure(): void
    {
        $email     = 'experience-suppression-structure@test.fr';
        $structure = $this->createStructureUser($email, 'Structure Suppression E2E');
        $profile   = $structure->getOrganizationProfile();
        self::assertNotNull($profile);
        $profile
            ->setSiret('12345678901234')
            ->setDescription('Description de la structure à effacer.');
        $this->em->flush();
        $userId    = $structure->getId();
        $profileId = $profile->getId();
        self::assertNotNull($profile->getContactEmail(), 'Le helper donne un email de contact.');

        $this->loginAs($structure);
        $this->client->request('GET', '/profil/rgpd');
        $this->assertResponseIsSuccessful();
        $token = $this->getCsrfTokenFromHtml('#form-delete-account input[name="_token"]');
        self::assertNotSame('', $token);

        $this->client->request('POST', '/profil/rgpd/delete-request', ['_token' => $token]);
        $this->assertResponseRedirects('/');

        $this->em->clear();
        $user = $this->em->find(User::class, $userId);
        self::assertNotNull($user, 'La ligne users est gardée (anonymisation).');
        self::assertNotNull($user->getAnonymizedAt());

        $erased = $this->em->find(OrganizationProfile::class, $profileId);
        self::assertNotNull($erased, 'Le profil de la structure est effacé en place, pas supprimé.');
        self::assertSame(User::DELETED_ACCOUNT_NAME, $erased->getName());
        self::assertNull($erased->getSiret());
        self::assertNull($erased->getDescription());
        self::assertNull($erased->getContactEmail());
        self::assertTrue($erased->isStructurePartner(), 'Le statut partenaire est gardé.');
    }

    /**
     * Effacement du compte d'une demande de compte structure pas encore validée : le
     * choix « Structure » fait à l'inscription et les dates de la demande sont effacés
     * (AccountErasureService, ADR-0046) ; la demande sort donc de la liste de l'équipe.
     * Même chose pour une inscription « Structure » dont la demande n'a pas été envoyée
     * (aucun profil) : seul le marqueur existe, il est effacé.
     */
    public function testSuppressionDuCompteEffaceLaDemandeDeStructure(): void
    {
        $pending  = $this->createPendingOrganisationUser('experience-suppression-attente@test.fr', 'pending');
        $toSend   = $this->createPendingOrganisationUser('experience-suppression-a-envoyer@test.fr');
        $repository = $this->em->getRepository(OrganizationProfile::class);
        self::assertSame(1, $repository->countPendingStructureApplications(), 'La demande en attente est listée.');
        $pendingId = $pending->getId();
        $toSendId  = $toSend->getId();

        foreach ([$pending, $toSend] as $account) {
            $this->switchTo($account);
            $this->client->request('GET', '/profil/rgpd');
            $this->assertResponseIsSuccessful();
            $token = $this->getCsrfTokenFromHtml('#form-delete-account input[name="_token"]');
            $this->client->request('POST', '/profil/rgpd/delete-request', ['_token' => $token]);
            $this->assertResponseRedirects('/');
        }

        $this->em->clear();
        $erasedPending = $this->em->find(User::class, $pendingId);
        self::assertNotNull($erasedPending);
        self::assertNull($erasedPending->getStructureRequestedAt());
        self::assertNull($erasedPending->getStructureRequestStatus());
        $profile = $erasedPending->getOrganizationProfile();
        self::assertNotNull($profile, 'Le profil est effacé en place, pas supprimé.');
        self::assertSame(User::DELETED_ACCOUNT_NAME, $profile->getName());
        self::assertNull($profile->getStructureApplicationAt());
        self::assertNull($profile->getStructureRejectedAt());
        self::assertSame(0, $repository->countPendingStructureApplications(), 'La demande sort de la liste de l\'équipe.');

        $erasedToSend = $this->em->find(User::class, $toSendId);
        self::assertNotNull($erasedToSend);
        self::assertNull($erasedToSend->getStructureRequestedAt());
        self::assertNull($erasedToSend->getOrganizationProfile());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Tableau de bord des demandes et des artistes (D3, D7)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Tableau de bord d'une demande de compte structure, selon son état : pastille,
     * tuile « Compte structure » et lien vers le formulaire. Jamais l'ancienne ligne
     * « Profil public : bazaart.fr/… » (adresse qui n'existe pas).
     */
    public function testTableauDeBordEnAttenteAfficheLeStatut(): void
    {
        // État => [pastille, titre de la tuile, lien vers le formulaire].
        $cases = [
            'to_send'  => ['Structure en attente', 'Demande à envoyer', 'Remplir ma demande →'],
            'pending'  => ['Structure en attente', 'Demande en cours d\'examen', 'Voir ma demande →'],
            'rejected' => ['Demande structure refusée', 'Demande refusée', 'Corriger et renvoyer ma demande →'],
        ];

        foreach ($cases as $status => [$pill, $tileTitle, $linkText]) {
            $this->switchTo($this->createPendingOrganisationUser(sprintf('experience-tdb-%s@test.fr', $status), $status));
            $crawler = $this->client->request('GET', self::DASHBOARD_URL);
            $this->assertResponseIsSuccessful(sprintf('Tableau de bord d\'une demande « %s ».', $status));

            self::assertSame([$pill], $this->dashboardPills($crawler), sprintf('Demande « %s » : pastille.', $status));

            $tile = $crawler->filter('section[aria-label="Demande de compte structure"]');
            self::assertCount(1, $tile, sprintf('Demande « %s » : tuile de la demande.', $status));
            self::assertSame($tileTitle, trim($tile->filter('.tile__title')->text()));
            $link = $tile->filter(sprintf('a[href="%s"]', self::STRUCTURE_REGISTER_URL));
            self::assertCount(1, $link);
            self::assertSame($linkText, trim($link->text()));

            // Ni profil artiste, ni l'ancienne adresse publique inventée.
            self::assertCount(0, $crawler->filter(sprintf('a[href^="%s"]', self::ARTIST_PROFILE_URL)));
            self::assertStringNotContainsString('Profil public : bazaart.fr/', (string) $this->client->getResponse()->getContent());

            // Tuile « Abonnement » en « vous », comme le reste de la page (D9).
            self::assertStringContainsString(
                'Vous n\'avez pas encore d\'abonnement',
                $crawler->filter('section[aria-label="Abonnement"]')->text(),
                sprintf('Demande « %s » : abonnement en « vous ».', $status),
            );
        }
    }

    /**
     * Tableau de bord d'un artiste : lien discret « Vous représentez une structure ? »
     * vers le formulaire de demande (D7). Avec une demande en cours, le lien donne son
     * état ; avec une demande refusée, il propose de la corriger.
     */
    public function testTableauDeBordArtisteProposeLeLienStructure(): void
    {
        $this->loginAs($this->createArtistUser('experience-tdb-artiste@test.fr'));
        $crawler = $this->client->request('GET', self::DASHBOARD_URL);
        $this->assertResponseIsSuccessful();
        self::assertSame(['★ Artiste'], $this->dashboardPills($crawler));
        $this->assertStructureLink($crawler, 'Vous représentez une structure ?');
        // L'artiste garde le « tu » dans la tuile « Abonnement ».
        self::assertStringContainsString(
            'Tu n\'as pas encore d\'abonnement',
            $crawler->filter('section[aria-label="Abonnement"]')->text(),
        );

        // Artiste qui a envoyé une demande (état C).
        $candidate = $this->createArtistUser('experience-tdb-artiste-candidat@test.fr');
        $this->createApplication($candidate);
        $this->switchTo($candidate);
        $crawler = $this->client->request('GET', self::DASHBOARD_URL);
        $this->assertResponseIsSuccessful();
        self::assertSame(['★ Artiste', 'Structure en attente'], $this->dashboardPills($crawler));
        $this->assertStructureLink($crawler, 'Demande de compte structure en cours d\'examen');

        // Artiste dont la demande a été refusée.
        $rejected = $this->createArtistUser('experience-tdb-artiste-refusee@test.fr');
        $this->createApplication($rejected, true);
        $this->switchTo($rejected);
        $crawler = $this->client->request('GET', self::DASHBOARD_URL);
        $this->assertResponseIsSuccessful();
        $this->assertStructureLink($crawler, 'Demande de compte structure refusée : la corriger');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Annuaire et navigation (D6, D9)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Annuaire des artistes (/profile/artist/directory, ouvert à l'admin comme à un
     * abonné) : seuls les comptes artistes y figurent. Ni l'ancien profil artiste
     * d'une structure validée, ni le profil d'un artiste dont le compte est supprimé.
     */
    public function testAnnuaireNeListeQueLesComptesArtistes(): void
    {
        $this->createArtistProfile($this->createArtistUser('experience-annuaire-artiste@test.fr'), 'Artiste Annuaire E2E');
        $this->createArtistProfile($this->createStructureUser('experience-annuaire-structure@test.fr'), 'Ancien Profil Structure E2E');

        $deleted = $this->createArtistUser('experience-annuaire-supprime@test.fr');
        $this->createArtistProfile($deleted, 'Artiste Supprimé E2E');
        // Compte supprimé (RGPD) : date d'anonymisation posée. La colonne est de type
        // « datetime » : Doctrine n'y accepte qu'un \DateTime, pas un \DateTimeImmutable.
        $deleted->setAnonymizedAt(new \DateTime('-1 day'));
        $this->em->flush();

        $this->loginAs($this->createAdminUser('experience-annuaire-admin@test.fr'));
        $crawler = $this->client->request('GET', '/profile/artist/directory');
        $this->assertResponseIsSuccessful();

        $names = $crawler->filter('.dir-card__name')->each(static fn (Crawler $name): string => trim($name->text()));
        self::assertSame(['Artiste Annuaire E2E'], $names);
    }

    /**
     * Barre de navigation (_partials/sidebar_artiste.html.twig) selon le compte :
     *   - structure validée : pilule « STRUCT. », liens de l'espace structure,
     *     « Paramètres » vers le profil de la structure, aucun lien vers le profil
     *     artiste ; la même barre sur /structure/dashboard (notifications, tableau de
     *     bord, opportunités, forum, mes données), sans l'adresse inventée
     *     « bazaart.fr/struct/ » ;
     *   - demande en cours d'examen : pilule « STRUCT. » en pointillé et rôle
     *     « Structure en attente », « Ma demande structure », pas de « Paramètres » ;
     *   - ROLE_PROJECT seul : pilule « MEMBRE », « Profil public » et « Paramètres »
     *     vers le profil artiste.
     */
    public function testNavigationStructureSansLiensArtiste(): void
    {
        $this->loginAs($this->createStructureUser('experience-nav-structure@test.fr', 'Structure Navigation E2E'));

        // ── Structure validée, page commune (notifications) ─────────────────
        $crawler = $this->client->request('GET', '/notifications');
        $this->assertResponseIsSuccessful();
        $this->assertStructureSidebar($crawler);

        // ── Structure validée, son espace : la même barre ───────────────────
        $crawler = $this->client->request('GET', self::STRUCTURE_DASHBOARD_URL);
        $this->assertResponseIsSuccessful();
        $links = $this->assertStructureSidebar($crawler);
        self::assertCount(1, $crawler->filter('aside.sd-side a#notif-link'));
        self::assertCount(1, $crawler->filter('#notif-count'));
        foreach (['/dashboard', '/resources', '/forum', '/profil/rgpd'] as $href) {
            self::assertContains($href, $links, sprintf('L\'espace structure doit avoir le lien %s.', $href));
        }
        self::assertStringNotContainsString('bazaart.fr/struct/', (string) $this->client->getResponse()->getContent());

        // ── Demande en cours d'examen ──────────────────────────────────────
        $this->switchTo($this->createPendingOrganisationUser('experience-nav-en-attente@test.fr', 'pending'));
        $crawler = $this->client->request('GET', '/notifications');
        $this->assertResponseIsSuccessful();
        // Mêmes mots que la pastille de /dashboard : « Structure en attente », pas « Membre ».
        self::assertSame('STRUCT.', trim($crawler->filter('aside.sd-side .sd-role-pill--pending [aria-hidden="true"]')->text()));
        self::assertSame('Structure en attente', trim($crawler->filter('aside.sd-side .sd-role-pill .sr-only')->text()));
        self::assertSame('Structure en attente', trim($crawler->filter('aside.sd-side .sd-user__role')->text()));
        $links = $this->sidebarLinks($crawler);
        self::assertSame(self::STRUCTURE_REGISTER_URL, $links['Ma demande structure'] ?? null);
        self::assertArrayNotHasKey('Paramètres', $links);
        self::assertArrayNotHasKey('Profil public', $links);
        self::assertArrayNotHasKey('Espace structure', $links);
        self::assertCount(0, $crawler->filter(sprintf('a[href^="%s"]', self::ARTIST_PROFILE_URL)));

        // ── ROLE_PROJECT seul ──────────────────────────────────────────────
        $this->switchTo($this->createTestUser('experience-nav-projet@test.fr', self::PASSWORD, ['ROLE_PROJECT']));
        $crawler = $this->client->request('GET', '/notifications');
        $this->assertResponseIsSuccessful();
        self::assertSame('MEMBRE', trim($crawler->filter('aside.sd-side .sd-role-pill')->text()));
        $links = $this->sidebarLinks($crawler);
        self::assertSame(self::ARTIST_PROFILE_URL, $links['Profil public'] ?? null);
        self::assertSame(self::ARTIST_PROFILE_EDIT_URL, $links['Paramètres'] ?? null);
        self::assertArrayNotHasKey('Ma demande structure', $links);
        self::assertArrayNotHasKey('Espace structure', $links);
    }

    /**
     * Lien du droit de rectification (art. 16) sur « Mes données » (/profil/rgpd) et
     * sur la politique de confidentialité (/confidentialite) : il mène aux paramètres
     * du compte, avec la règle de la barre latérale (ADR-0046, §5 et §13) :
     *   - artiste : profil artiste (/profile/artist/edit) ;
     *   - structure validée : profil de la structure (/profile/organization/edit),
     *     et non le profil artiste, qui lui est refusé ;
     *   - demande de compte structure : sa demande (/structure/register), où le profil
     *     se complète et se corrige avant la validation ;
     *   - visiteur (confidentialité seulement) : le profil artiste, comme avant ; la
     *     page exige la connexion.
     */
    public function testLienDeRectificationMeneAuxParametresDuCompte(): void
    {
        $cases = [
            'artiste'           => [$this->createArtistUser('experience-rectif-artiste@test.fr'), self::ARTIST_PROFILE_EDIT_URL],
            'structure validée' => [$this->createStructureUser('experience-rectif-structure@test.fr'), self::ORG_PROFILE_EDIT_URL],
            'demande en cours'  => [$this->createPendingOrganisationUser('experience-rectif-en-attente@test.fr', 'pending'), self::STRUCTURE_REGISTER_URL],
            'demande refusée'   => [$this->createPendingOrganisationUser('experience-rectif-refusee@test.fr', 'rejected'), self::STRUCTURE_REGISTER_URL],
        ];

        foreach ($cases as $label => [$user, $expectedUrl]) {
            $this->switchTo($user);

            $crawler = $this->client->request('GET', '/profil/rgpd');
            $this->assertResponseIsSuccessful();
            self::assertSame($expectedUrl, $this->rectificationLink($crawler, '.rgpd-right-item', 'Art. 16'), sprintf('Mes données, %s.', $label));

            $crawler = $this->client->request('GET', '/confidentialite');
            $this->assertResponseIsSuccessful();
            self::assertSame($expectedUrl, $this->rectificationLink($crawler, 'li', 'Droit de rectification'), sprintf('Confidentialité, %s.', $label));
        }

        // Visiteur : la page publique garde le lien du profil artiste (connexion exigée).
        $this->client->restart();
        $crawler = $this->client->request('GET', '/confidentialite');
        $this->assertResponseIsSuccessful();
        self::assertSame(self::ARTIST_PROFILE_EDIT_URL, $this->rectificationLink($crawler, 'li', 'Droit de rectification'));
    }

    // ═════════════════════════════════════════════════════════════════════
    // Helpers
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Adresse du lien contenu dans le seul bloc $selector dont le texte contient
     * $marker (par exemple l'item « Art. 16 » de la page Mes données).
     */
    private function rectificationLink(Crawler $crawler, string $selector, string $marker): ?string
    {
        $items = $crawler->filter($selector)->reduce(
            static fn (Crawler $item): bool => str_contains($item->text(), $marker),
        );
        self::assertCount(1, $items, sprintf('Un seul bloc « %s » attendu.', $marker));
        $links = $items->filter('a');
        self::assertCount(1, $links, sprintf('Un seul lien attendu dans le bloc « %s ».', $marker));

        return $links->attr('href');
    }

    /**
     * « Autre navigateur » : cookies vidés, puis connexion du compte (voir le
     * docblock de loginAs() : loginUser() ne change pas de compte dans une session
     * déjà renouvelée).
     */
    private function switchTo(User $user): void
    {
        $this->client->restart();
        $this->loginAs($user);
    }

    /**
     * Champs d'un envoi complet du formulaire de matching, SANS jeton CSRF : la garde
     * des comptes structure doit répondre avant le contrôle du jeton.
     *
     * @return array<string, string>
     */
    private function matchingFormFields(): array
    {
        return [
            'step'         => '3',
            'display_name' => 'Nom Artiste Pirate',
            'location'     => 'Paris, France',
        ];
    }

    /** Réponse de refus du matching à un appel XHR : 403 JSON avec le message. */
    private function assertMatchingJsonRefusal(): void
    {
        $this->assertResponseStatusCodeSame(403);
        self::assertTrue($this->client->getResponse()->headers->contains('Content-Type', 'application/json'));
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['error' => self::MATCHING_DENIED], $payload);
    }

    /**
     * Appels JavaScript (XHR) et formulaires (POST) de l'atelier : refus 403, jamais
     * de redirection (AtelierAccessDeniedHandler n'agit que sur les pages en GET).
     */
    private function assertAtelierStillForbidden(): void
    {
        $this->client->xmlHttpRequest('GET', '/atelier');
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/atelier/visite-guidee/vue', ['_token' => 'jeton-invente']);
        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * Pastilles de rôle du tableau de bord (tuile « Bienvenue »), dans l'ordre.
     *
     * @return list<string>
     */
    private function dashboardPills(Crawler $crawler): array
    {
        return array_values($crawler
            ->filter('.db-hello .pill-row .pill')
            ->each(static fn (Crawler $pill): string => trim($pill->text())));
    }

    /** Lien discret vers le formulaire de demande (tuile « Mon profil » d'un artiste). */
    private function assertStructureLink(Crawler $crawler, string $text): void
    {
        $link = $crawler->filter('a.db-structure-link');
        self::assertCount(1, $link);
        self::assertSame($text, trim($link->text()));
        self::assertSame(self::STRUCTURE_REGISTER_URL, $link->attr('href'));
    }

    /**
     * Liens de la barre de navigation, libellé => adresse (le texte d'un lien est son
     * libellé, les icônes SVG n'ayant pas de texte).
     *
     * @return array<string, string>
     */
    private function sidebarLinks(Crawler $crawler): array
    {
        $links = [];
        foreach ($crawler->filter('aside.sd-side a.sd-link') as $node) {
            $link = new Crawler($node);
            $links[trim($link->text())] = (string) $link->attr('href');
        }

        return $links;
    }

    /**
     * Barre de navigation d'une structure validée ; renvoie ses liens (adresses).
     *
     * @return list<string>
     */
    private function assertStructureSidebar(Crawler $crawler): array
    {
        // Abréviation à l'écran, mot entier pour les lecteurs d'écran.
        self::assertSame('STRUCT.', trim($crawler->filter('aside.sd-side .sd-role-pill [aria-hidden="true"]')->text()));
        self::assertSame('Structure', trim($crawler->filter('aside.sd-side .sd-role-pill .sr-only')->text()));
        self::assertSame('Structure', trim($crawler->filter('aside.sd-side .sd-user__role')->text()));

        $links = $this->sidebarLinks($crawler);
        self::assertSame(self::STRUCTURE_DASHBOARD_URL, $links['Espace structure'] ?? null);
        self::assertSame('/resources/submit', $links['Publier une offre'] ?? null);
        self::assertSame('/resources/my', $links['Mes publications'] ?? null);
        self::assertSame(self::ORG_PROFILE_URL, $links['Profil de la structure'] ?? null);
        self::assertSame(self::ORG_PROFILE_EDIT_URL, $links['Paramètres'] ?? null);
        self::assertArrayNotHasKey('Profil public', $links);
        self::assertArrayNotHasKey('Ma demande structure', $links);

        // Aucun lien vers le profil artiste, ni dans la barre ni ailleurs dans la page.
        self::assertCount(0, $crawler->filter(sprintf('a[href^="%s"]', self::ARTIST_PROFILE_URL)));

        return array_values($links);
    }

    /**
     * Télécharge l'export RGPD du compte connecté et le décode.
     *
     * @return array<string, mixed>
     */
    private function downloadExport(): array
    {
        $this->client->request('GET', '/profil/rgpd/export');
        $this->assertResponseIsSuccessful();
        self::assertTrue($this->client->getResponse()->headers->contains('Content-Type', 'application/json'));

        $export = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($export);
        self::assertArrayHasKey('organization_profile', $export);
        self::assertArrayHasKey('user', $export);

        return $export;
    }

    /**
     * Champs enregistrés du profil de la structure, pour vérifier qu'un envoi refusé
     * n'a rien changé en base.
     *
     * @return array<string, string|null>
     */
    private function organisationSnapshot(string $email): array
    {
        $profile = $this->reloadProfile($email);

        return [
            'name'          => $profile->getName(),
            'structureType' => $profile->getStructureType()?->value,
            'contactEmail'  => $profile->getContactEmail(),
            'siret'         => $profile->getSiret(),
            'description'   => $profile->getDescription(),
            'websiteUrl'    => $profile->getWebsiteUrl(),
            'location'      => $profile->getLocation(),
            'logoPath'      => $profile->getLogoPath(),
        ];
    }

    /**
     * Fichiers logo_* du dossier des logos (vide si le dossier n'existe pas encore).
     *
     * @return list<string>
     */
    private function logoFiles(string $logoDir): array
    {
        $files = glob($logoDir . '/logo_*');

        return $files === false ? [] : $files;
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
