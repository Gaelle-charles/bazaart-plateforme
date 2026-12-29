<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\User;
use App\Service\MatchingFormSessionService;
use App\Service\SignupProfileSessionService;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Inscription « Structure » (ADR-0046, D1 et D2) : choix sur la page d'inscription,
 * rôles du compte créé, lien de confirmation, redirections après la confirmation et
 * après la connexion, et choix mémorisé par le bouton Google.
 *
 * Le choix visible s'appelle « Structure » (décision prise après la spécification) ;
 * sa valeur technique reste 'organisation' partout : paramètre ?profil=organisation,
 * champ caché profile_type, attribut data-profile-type, SignupProfileType::Organisation.
 * Les noms de méthodes gardent le mot « Organisation » de la spécification : ce sont
 * des identifiants, comme la valeur technique.
 *
 * Conventions des E2E (spécification, section 7) :
 *   - les redirections ne sont pas suivies (followRedirects(false)) : chaque test
 *     vérifie lui-même les 302 ;
 *   - chaque test utilise ses propres adresses email (préfixe « signup- ») ;
 *   - les jetons CSRF sont lus dans le HTML rendu, jamais générés par le conteneur ;
 *   - le lien de confirmation se lit dans le contexte du TemplatedEmail, juste après
 *     la requête qui l'envoie ;
 *   - « autre navigateur » : $this->client->restart() vide les cookies, donc la session.
 */
class StructureSignupTest extends AbstractE2ETestCase
{
    /**
     * Clé de session de l'intention d'inscription (ADR-0033) : même valeur que la
     * constante privée AuthController::SESSION_INTENT_KEY. Une inscription
     * « Structure » doit l'effacer (spécification, section 4.5).
     */
    private const string REGISTER_INTENT_SESSION_KEY = 'bazaart_register_intent';

    /**
     * Page mémorisée par le pare-feu avant la connexion (TargetPathTrait, pare-feu
     * « main ») : '_security.' . nom du pare-feu . '.target_path'.
     */
    private const string TARGET_PATH_SESSION_KEY = '_security.main.target_path';

    /** Mot de passe des inscriptions de ce fichier (politique CDC §9 respectée). */
    private const string PASSWORD = 'MotDePasse123!';

    protected function setUp(): void
    {
        parent::setUp();

        // Comme les autres E2E : base vidée avant chaque test. Les emails restent
        // uniques par test (convention de la spécification), ce qui permet aussi de
        // lire un test sans craindre un compte laissé par un autre.
        $this->purgeDatabase();
    }

    // ═════════════════════════════════════════════════════════════════════
    // Page d'inscription : le choix « Artiste » ou « Structure »
    // ═════════════════════════════════════════════════════════════════════

    /**
     * GET /register sans paramètre : deux choix, « Artiste » sélectionné par défaut.
     * Le formulaire envoie profile_type=artiste, le bouton Google n'a pas de paramètre
     * et le champ « Nom affiché » (nom de scène) est visible.
     */
    public function testPageInscriptionProposeLesDeuxChoix(): void
    {
        $crawler = $this->client->request('GET', '/register');
        $this->assertResponseIsSuccessful();

        // Deux liens de choix, dans le groupe « Je suis… ».
        self::assertCount(2, $crawler->filter('.auth-type-selector .auth-type-option'));

        $artist    = $crawler->filter('a.auth-type-option[data-profile-type="artiste"]');
        $structure = $crawler->filter('a.auth-type-option[data-profile-type="organisation"]');
        self::assertSame('Artiste', trim($artist->text()));
        // Libellé visible « Structure » ; la valeur technique reste 'organisation'.
        self::assertSame('Structure', trim($structure->text()));

        // « Artiste » est le choix actif : attribut aria-current et classe active.
        self::assertSame('true', $artist->attr('aria-current'));
        self::assertStringContainsString('auth-type-option--active', (string) $artist->attr('class'));
        self::assertNull($structure->attr('aria-current'), '« Structure » ne doit pas être le choix actif par défaut.');

        // Valeur envoyée au contrôleur.
        self::assertSame('artiste', $crawler->filter('input[name="profile_type"]')->attr('value'));

        // Bouton Google sans paramètre : un nouveau compte Google sera artiste.
        self::assertSame('/connect/google', $crawler->filter('#auth-google-btn')->attr('href'));

        // Le nom de scène et le texte d'aide de l'artiste sont visibles, pas celui de la structure.
        self::assertCount(0, $crawler->filter('#auth-display-name-field[hidden]'));
        self::assertCount(0, $crawler->filter('#auth-type-hint-artiste[hidden]'));
        self::assertCount(1, $crawler->filter('#auth-type-hint-organisation[hidden]'));

        // Lecteurs d'écran : les deux choix sont décrits par la zone d'aide, annoncée
        // quand le script change d'aide.
        self::assertCount(2, $crawler->filter('a.auth-type-option[aria-describedby="auth-type-hints"]'));
        self::assertCount(1, $crawler->filter('#auth-type-hints[aria-live="polite"] #auth-type-hint-artiste'));
        self::assertCount(1, $crawler->filter('#auth-type-hints[aria-live="polite"] #auth-type-hint-organisation'));

        // Exemple d'adresse neutre, valable pour les deux choix.
        self::assertSame('nom@exemple.com', $crawler->filter('#auth-email')->attr('placeholder'));
    }

    /**
     * GET /register?profil=organisation (lien partagé, choix sans JavaScript, retour
     * après la limite de débit) : « Structure » est présélectionné, le champ caché vaut
     * 'organisation', le bouton Google porte le choix et le nom de scène est caché.
     */
    public function testPageInscriptionPreselectionneOrganisation(): void
    {
        $crawler = $this->client->request('GET', '/register?profil=organisation');
        $this->assertResponseIsSuccessful();

        $artist    = $crawler->filter('a.auth-type-option[data-profile-type="artiste"]');
        $structure = $crawler->filter('a.auth-type-option[data-profile-type="organisation"]');

        // « Structure » porte aria-current (et la classe active), « Artiste » non.
        self::assertSame('Structure', trim($structure->text()));
        self::assertSame('true', $structure->attr('aria-current'));
        self::assertStringContainsString('auth-type-option--active', (string) $structure->attr('class'));
        self::assertNull($artist->attr('aria-current'));

        // Champ caché envoyé au contrôleur : valeur technique 'organisation'.
        self::assertSame('organisation', $crawler->filter('input[name="profile_type"]')->attr('value'));

        // Le bouton Google porte le choix : GoogleController::connect() le mémorise.
        self::assertStringContainsString('profil=organisation', (string) $crawler->filter('#auth-google-btn')->attr('href'));

        // Pas de nom de scène pour une structure : le champ a l'attribut hidden
        // (rendu serveur, sans attendre le JavaScript). Texte d'aide de la structure visible.
        self::assertCount(1, $crawler->filter('#auth-display-name-field[hidden]'));
        self::assertCount(1, $crawler->filter('#auth-type-hint-artiste[hidden]'));
        self::assertCount(0, $crawler->filter('#auth-type-hint-organisation[hidden]'));
    }

    // ═════════════════════════════════════════════════════════════════════
    // Inscription : rôles du compte créé
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Sans profile_type, ou avec une valeur inconnue (liste blanche de
     * SignupProfileType::fromRequestValue()), l'inscription crée un compte artiste :
     * rôles stockés ['ROLE_ARTIST'], sans marqueur de demande de compte structure.
     */
    public function testInscriptionArtisteParDefaut(): void
    {
        // 1. Formulaire sans le champ profile_type (ancien formulaire, robot…).
        $this->register('signup-sans-choix@test.fr', profileType: null);
        $this->assertResponseRedirects('/verifier-email/confirmation');

        // 2. Valeur inconnue : traitée comme « Artiste », jamais comme une structure.
        $this->register('signup-choix-inconnu@test.fr', profileType: 'n-importe-quoi');
        $this->assertResponseRedirects('/verifier-email/confirmation');

        foreach (['signup-sans-choix@test.fr', 'signup-choix-inconnu@test.fr'] as $email) {
            $user = $this->reloadUser($email);
            self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles(), $email . ' doit être un compte artiste.');
            self::assertNull($user->getStructureRequestedAt(), $email . ' ne doit pas avoir de demande de compte structure.');
            self::assertNull($user->getStructureRequestStatus());
        }
    }

    /**
     * profile_type=organisation : compte sans aucun rôle stocké, marqueur de demande
     * posé (état « à envoyer »), lien de confirmation SANS intention matching, et rien
     * en session qui pourrait mener au formulaire de matching (qui donnerait ROLE_ARTIST) :
     * ni données de matching (le nom de scène saisi n'y est pas recopié), ni intention
     * d'inscription capturée en GET.
     */
    public function testInscriptionOrganisationCreeUnCompteSansRoleArtiste(): void
    {
        $email = 'signup-structure@test.fr';

        // Arrivée depuis le mur de connexion du matching (?intent=matching) : pour un
        // artiste, cette intention voyagerait dans le lien de confirmation (ADR-0033).
        $this->client->request('GET', '/register?profil=organisation&intent=matching');
        $this->assertResponseIsSuccessful();
        self::assertSame('matching', $this->session()->get(self::REGISTER_INTENT_SESSION_KEY), 'Précondition : intention capturée.');
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        // Nom de scène saisi quand même (champ caché par le gabarit, envoyé par un
        // navigateur sans JavaScript ou un formulaire trafiqué) : il doit être ignoré.
        $this->client->request('POST', '/register', $this->registrationFields($email, $csrfToken, 'organisation') + [
            'display_name' => 'Nom de scène à ignorer',
        ]);
        $this->assertResponseRedirects('/verifier-email/confirmation');

        // Email de confirmation : un seul, à l'adresse inscrite, lien sans intent=.
        self::assertEmailCount(1);
        $verifyUrl = $this->lastVerifyUrl();
        self::assertEmailAddressContains($this->lastTemplatedEmail(), 'To', $email);
        self::assertStringNotContainsString('intent=', $verifyUrl, 'Le lien d\'un compte « Structure » ne porte pas l\'intention matching.');

        // Session : ni données de matching (pas de nom de scène recopié), ni intention.
        $session = $this->session();
        self::assertFalse($session->has(MatchingFormSessionService::SESSION_KEY), 'Aucune donnée de matching pour une inscription « Structure ».');
        self::assertFalse($session->has(self::REGISTER_INTENT_SESSION_KEY), 'L\'intention d\'inscription est effacée.');

        // Base : aucun rôle stocké, marqueur posé, demande « à envoyer », email à confirmer.
        $user = $this->reloadUser($email);
        self::assertSame([], $user->getStoredRoles());
        self::assertNotNull($user->getStructureRequestedAt());
        self::assertSame('to_send', $user->getStructureRequestStatus());
        self::assertFalse($user->isVerified());
        self::assertNull($user->getOrganizationProfile(), 'Le profil de la structure n\'est créé que par la demande (/structure/register).');
    }

    /**
     * Limite de débit dépassée (5 inscriptions par 15 minutes en production) : le retour
     * vers /register garde le choix « Structure » (/register?profil=organisation) et
     * aucun compte n'est créé.
     *
     * En test, register_limiter accepte 1 000 essais (config/packages/framework.yaml,
     * when@test) : le test épuise lui-même le compteur de l'adresse IP du navigateur
     * de test (127.0.0.1), puis le remet à zéro dans un finally. Sans cette remise à
     * zéro, toutes les inscriptions des tests suivants seraient refusées (compteurs
     * stockés dans Redis, partagés entre les requêtes et entre les tests).
     */
    public function testLimiteDeDebitGardeLeChoixOrganisation(): void
    {
        $email = 'signup-limite@test.fr';

        $this->client->request('GET', '/register?profil=organisation');
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $limiter = $this->registerLimiter();
        $limiter->reset();
        // 1 000 jetons consommés d'un coup : le prochain essai (celui du contrôleur) est refusé.
        self::assertTrue($limiter->consume(1000)->isAccepted(), 'Précondition : les 1 000 essais du test sont consommés.');

        try {
            $this->client->request('POST', '/register', $this->registrationFields($email, $csrfToken, 'organisation'));

            // Retour vers la page d'inscription, choix « Structure » gardé dans l'adresse.
            $this->assertResponseRedirects('/register?profil=organisation');
            self::assertEmailCount(0);
            self::assertNull($this->findUser($email), 'Aucun compte ne doit être créé quand la limite est atteinte.');

            // La page rouverte affiche le message et présélectionne « Structure ».
            $crawler = $this->client->followRedirect();
            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('.auth-flash-error', 'Trop de tentatives d\'inscription');
            self::assertSame('organisation', $crawler->filter('input[name="profile_type"]')->attr('value'));
            self::assertSame('true', $crawler->filter('a.auth-type-option[data-profile-type="organisation"]')->attr('aria-current'));
        } finally {
            // Compteur relu dans le conteneur courant (le noyau a redémarré entre deux
            // requêtes), puis remis à zéro pour les tests suivants.
            $this->registerLimiter()->reset();
        }
    }

    // ═════════════════════════════════════════════════════════════════════
    // Lien de confirmation : arrivée sur le formulaire de demande
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Lien de confirmation ouvert dans un AUTRE navigateur (session vide) : la page
     * demande le mot de passe choisi à l'inscription (décision de Gaëlle du
     * 29/12/2026, ADR-0043). Avec ce mot de passe, la personne est connectée et
     * arrive sur /structure/register. Le choix est lu en base
     * (User::$structureRequestedAt), pas en session. La page affiche la variante
     * « Dernière étape » du formulaire.
     *
     * Le navigateur de l'inscription, lui, est connecté dès le clic : voir
     * SignupWithSomeoneElsesAddressTest.
     */
    public function testConfirmationEmailOrganisationRedirigeVersLeFormulaireStructure(): void
    {
        $email     = 'signup-confirmation@test.fr';
        $verifyUrl = $this->registerAsStructure($email);

        // Autre navigateur : plus de cookie, donc plus de session.
        $this->client->restart();
        $this->client->request('GET', $verifyUrl);

        // La page du mot de passe, neutre ; l'adresse n'est pas encore confirmée.
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('input[type="password"][name="password"]');
        self::assertFalse($this->reloadUser($email)->isVerified(), 'Le clic seul ne confirme pas l\'adresse dans un autre navigateur.');

        $this->client->request('POST', $verifyUrl, [
            'password'    => self::PASSWORD,
            '_csrf_token' => $this->getCsrfTokenFromHtml('input[name="_csrf_token"]'),
        ]);
        $this->assertResponseRedirects('/structure/register');

        // Email confirmé en base.
        self::assertTrue($this->reloadUser($email)->isVerified());

        // Connecté : le formulaire s'ouvre (pas de renvoi vers /login), variante
        // « Dernière étape », avec le message de bienvenue de la confirmation.
        $this->client->request('GET', '/structure/register');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.reg-hero__eyebrow', 'Dernière étape');
        $this->assertSelectorTextContains('h1.reg-hero__title', 'Présentez votre');
        $this->assertSelectorExists('#structure-form');
        $this->assertSelectorTextContains('.flash--success', 'Adresse email confirmée.');
    }

    /**
     * Second clic sur le même lien, dans un autre navigateur, une fois l'adresse
     * confirmée : depuis le 29/12/2026 (ADR-0043), le lien ne connecte plus
     * personne. Page de connexion, avec un message neutre ; la connexion par le
     * formulaire mène ensuite au formulaire structure, comme toute connexion d'une
     * demande pas encore envoyée (PostLoginRedirectResolver, étape 0).
     */
    public function testSecondClicSurLeLienMeneALaConnexionPuisAuFormulaireStructure(): void
    {
        $email     = 'signup-second-clic@test.fr';
        $verifyUrl = $this->registerAsStructure($email);

        // Premier clic, dans le navigateur de l'inscription : connecté tout de suite.
        $this->client->request('GET', $verifyUrl);
        $this->assertResponseRedirects('/structure/register');
        self::assertTrue($this->reloadUser($email)->isVerified(), 'Précondition : le premier clic confirme l\'email.');

        // Second clic, dans un autre navigateur : le compte est déjà vérifié.
        $this->client->restart();
        $this->client->request('GET', $verifyUrl);
        $this->assertResponseRedirects('/login');

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.auth-flash-info', 'Ce compte est déjà confirmé. Il ne reste plus qu\'à se connecter.');

        // Pas connecté par ce clic : le formulaire structure renvoie vers /login.
        $this->client->request('GET', '/structure/register');
        $this->assertResponseRedirects('/login');

        // Connexion par le formulaire : direction le formulaire structure.
        $this->loginThroughForm($email, self::PASSWORD);
        $this->assertResponseRedirects('/structure/register');
        $this->client->request('GET', '/structure/register');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.reg-hero__eyebrow', 'Dernière étape');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Connexion par le formulaire
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Demande pas encore envoyée : chaque connexion mène à /structure/register, même
     * quand une autre page avait été demandée avant la connexion. Cette page mémorisée
     * est oubliée (PostLoginRedirectResolver, étape 0).
     */
    public function testConnexionSansDemandeEnvoyeeRedirigeVersLeFormulaireStructure(): void
    {
        $email = 'signup-connexion-a-envoyer@test.fr';
        $this->createPendingOrganisationUser($email);

        // Page protégée ouverte sans être connecté : le pare-feu renvoie vers /login
        // et mémorise la page demandée.
        $this->client->request('GET', '/dashboard');
        $this->assertResponseRedirects('/login');
        self::assertSame(
            'http://localhost/dashboard',
            $this->session()->get(self::TARGET_PATH_SESSION_KEY),
            'Précondition : la page demandée est mémorisée.',
        );

        $this->loginThroughForm($email, 'TestPass12!');

        // Formulaire de demande, pas le tableau de bord demandé.
        $this->assertResponseRedirects('/structure/register');
        self::assertFalse($this->session()->has(self::TARGET_PATH_SESSION_KEY), 'La page mémorisée est oubliée.');
    }

    /**
     * Une fois la demande envoyée, plus aucune redirection forcée : tableau de bord par
     * défaut (il affiche l'état de la demande), ou la page demandée avant la connexion.
     */
    public function testConnexionApresEnvoiNeForcePlusLeFormulaire(): void
    {
        // Demande en cours d'examen : tableau de bord.
        $pendingEmail = 'signup-connexion-envoyee@test.fr';
        $this->createPendingOrganisationUser($pendingEmail, 'pending');
        $this->loginThroughForm($pendingEmail, 'TestPass12!');
        $this->assertResponseRedirects('/dashboard');

        // Demande refusée, autre navigateur : la page demandée avant la connexion est suivie.
        $this->client->restart();
        $rejectedEmail = 'signup-connexion-refusee@test.fr';
        $this->createPendingOrganisationUser($rejectedEmail, 'rejected');
        $this->client->request('GET', '/notifications');
        $this->assertResponseRedirects('/login');
        $this->loginThroughForm($rejectedEmail, 'TestPass12!');
        $this->assertResponseRedirects('http://localhost/notifications');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Bouton Google
    // ═════════════════════════════════════════════════════════════════════

    /**
     * GET /connect/google mémorise le choix « Structure » en session avant de partir
     * chez Google (GoogleAuthenticator le lira au retour). Liste blanche : sans
     * paramètre ou avec une autre valeur, la clé est effacée, pour qu'un choix d'une
     * visite précédente ne puisse jamais resservir.
     */
    public function testBoutonGoogleMemoriseLeChoixOrganisation(): void
    {
        // Bouton Google de la page d'inscription avec « Structure » choisi.
        $this->client->request('GET', '/connect/google?profil=organisation');
        $this->assertGoogleRedirect();
        self::assertSame('organisation', $this->session()->get(SignupProfileSessionService::SESSION_KEY));

        // Bouton sans paramètre (page de connexion, ou « Artiste » choisi) : clé effacée.
        $this->client->request('GET', '/connect/google');
        $this->assertGoogleRedirect();
        self::assertFalse($this->session()->has(SignupProfileSessionService::SESSION_KEY));

        // Valeur hors liste blanche : la clé reste absente…
        $this->client->request('GET', '/connect/google?profil=admin');
        $this->assertGoogleRedirect();
        self::assertFalse($this->session()->has(SignupProfileSessionService::SESSION_KEY));

        // …et elle efface aussi un choix « Structure » mémorisé juste avant.
        $this->client->request('GET', '/connect/google?profil=organisation');
        self::assertSame('organisation', $this->session()->get(SignupProfileSessionService::SESSION_KEY));
        $this->client->request('GET', '/connect/google?profil=admin');
        $this->assertGoogleRedirect();
        self::assertFalse($this->session()->has(SignupProfileSessionService::SESSION_KEY));
    }

    // ═════════════════════════════════════════════════════════════════════
    // Helpers
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Champs d'un POST /register valide (prénom et nom obligatoires).
     *
     * @param string|null $profileType valeur du champ caché profile_type, ou null
     *                                 pour ne pas l'envoyer du tout
     *
     * @return array<string, string>
     */
    private function registrationFields(string $email, string $csrfToken, ?string $profileType): array
    {
        $fields = [
            'first_name'       => 'Awa',
            'last_name'        => 'Test',
            'email'            => $email,
            'password'         => self::PASSWORD,
            'confirm_password' => self::PASSWORD,
            '_csrf_token'      => $csrfToken,
        ];
        if ($profileType !== null) {
            $fields['profile_type'] = $profileType;
        }

        return $fields;
    }

    /**
     * Ouvre /register (jeton CSRF lu dans le HTML) puis envoie l'inscription.
     * La redirection n'est pas suivie : le test la vérifie.
     *
     * @param string|null $profileType voir registrationFields()
     */
    private function register(string $email, ?string $profileType): void
    {
        $this->client->request('GET', '/register');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/register', $this->registrationFields($email, $csrfToken, $profileType));
    }

    /**
     * Inscription « Structure » complète (page ouverte avec ?profil=organisation, comme
     * le lien « Structure »), puis lecture du lien de confirmation envoyé.
     *
     * @return string adresse absolue du lien de confirmation signé
     */
    private function registerAsStructure(string $email): string
    {
        $this->client->request('GET', '/register?profil=organisation');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/register', $this->registrationFields($email, $csrfToken, 'organisation'));
        $this->assertResponseRedirects('/verifier-email/confirmation');
        self::assertEmailCount(1);

        return $this->lastVerifyUrl();
    }

    /** Dernier email envoyé, qui doit être un TemplatedEmail (gabarits Twig). */
    private function lastTemplatedEmail(): TemplatedEmail
    {
        $email = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $email);

        return $email;
    }

    /**
     * Lien de confirmation du dernier email envoyé. À appeler juste après la requête
     * qui envoie : le journal des emails est vidé au redémarrage du noyau, à la
     * requête suivante.
     *
     * Le lien est lu dans la version texte de l'email (emails/verify_email.txt.twig),
     * et non dans le contexte du gabarit : Symfony vide ce contexte une fois l'email
     * rendu, à l'envoi (TemplatedEmail::markAsRendered()), donc getContext() est déjà
     * vide quand le test lit le message. Le gabarit texte n'échappe rien (extension
     * .txt) : l'adresse y est telle que générée, « & » compris.
     */
    private function lastVerifyUrl(): string
    {
        $textBody = $this->lastTemplatedEmail()->getTextBody();
        self::assertIsString($textBody, 'L\'email de confirmation doit avoir une version texte.');
        self::assertSame(
            1,
            preg_match('#https?://\S+/verifier-email\?\S+#', $textBody, $matches),
            'La version texte de l\'email doit contenir le lien de confirmation.',
        );

        return $matches[0];
    }

    /**
     * Session du navigateur de test, telle que la dernière requête l'a enregistrée.
     * Lire la session ne modifie rien : la requête suivante la recharge depuis le
     * stockage de test (fichiers).
     */
    private function session(): SessionInterface
    {
        return $this->client->getRequest()->getSession();
    }

    /**
     * Compteur de la limite de débit de /register pour l'adresse IP du navigateur de
     * test. Relu à chaque appel dans le conteneur courant : le noyau redémarre entre
     * deux requêtes, et l'état est de toute façon stocké hors du conteneur (Redis).
     */
    private function registerLimiter(): LimiterInterface
    {
        $factory = static::getContainer()->get('limiter.register_limiter');
        self::assertInstanceOf(RateLimiterFactory::class, $factory);

        return $factory->create('127.0.0.1');
    }

    /** 302 vers la page d'autorisation de Google (aucun appel réseau : simple redirection). */
    private function assertGoogleRedirect(): void
    {
        $this->assertResponseStatusCodeSame(302);
        self::assertStringStartsWith(
            'https://accounts.google.com/',
            (string) $this->client->getResponse()->headers->get('Location'),
        );
    }

    /** Compte relu en base (identity map vidée : les requêtes HTTP l'ont modifié). */
    private function findUser(string $email): ?User
    {
        $this->em->clear();

        return $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    /** Comme findUser(), pour un compte qui doit exister. */
    private function reloadUser(string $email): User
    {
        $user = $this->findUser($email);
        self::assertNotNull($user, sprintf('Le compte %s doit exister.', $email));

        return $user;
    }
}
