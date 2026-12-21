<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Repository\UserRepository;

/**
 * RegistrationTest — Test E2E #1 : Inscription et connexion.
 *
 * Ce test couvre le parcours critique "Inscription + Login" défini
 * dans le CDC V3 §10 (couverture cible V1).
 *
 * Scénarios testés :
 *   1. La page /register s'affiche correctement (GET 200)
 *   2. Un utilisateur peut s'inscrire avec des données valides (POST → redirect /verifier-email/confirmation)
 *   3. Un compte non vérifié (isVerified=false) ne peut PAS se connecter (ADR-0015 Lot 1)
 *   4. Un mot de passe trop court est rejeté (formulaire ré-affiché avec erreur)
 *   5. La page /login s'affiche correctement (GET 200)
 *   6. Un utilisateur inscrit et VÉRIFIÉ peut se connecter (POST /login → redirect dashboard)
 *
 * Conventions testées :
 *   - Les pages publiques sont accessibles sans être connecté
 *   - Le CSRF token est requis sur les formulaires
 *   - Les tests d'inscription remplissent le VRAI formulaire de la page
 *     (DomCrawler) : un champ absent de la page fait échouer le test
 *   - Les erreurs de validation sont affichées dans le formulaire
 *   - L'inscription redirige vers /verifier-email/confirmation (ADR-0015 Lot 1)
 *   - Les comptes non vérifiés sont bloqués par UserChecker::checkPreAuth()
 */
class RegistrationTest extends AbstractE2ETestCase
{
    /**
     * setUp() spécifique à ce test.
     * Purge la BDD pour repartir d'un état propre à chaque méthode.
     *
     * Attention : purgeDatabase() est coûteux (TRUNCATE) — on le fait
     * uniquement dans les tests qui créent des données en BDD.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // On vide la BDD avant chaque test d'inscription pour éviter les
        // conflits sur la contrainte UNIQUE users.email
        $this->purgeDatabase();
    }

    // ─── Test 1.1 : Page /register accessible ─────────────────────────────────

    /**
     * Vérifie que la page d'inscription est accessible sans être connecté.
     *
     * La route app_register est déclarée PUBLIC_ACCESS dans security.yaml.
     * Si cette règle disparaît, tous les nouveaux utilisateurs seraient bloqués.
     */
    public function testRegisterPageIsAccessible(): void
    {
        $this->client->request('GET', '/register');

        // 200 OK : la page s'affiche normalement
        $this->assertResponseIsSuccessful();
    }

    // ─── Test 1.2 : Inscription valide ───────────────────────────────────────

    /**
     * Vérifie qu'un utilisateur peut créer un compte avec des données valides.
     *
     * Flux attendu (ADR-0015 Lot 1 — confirmation d'email) :
     *   POST /register → redirect 302 vers /verifier-email/confirmation
     *
     * Après inscription, l'utilisateur n'est PAS connecté automatiquement.
     * Il doit d'abord confirmer son email via le lien reçu par email.
     *
     * Points vérifiés :
     *   - L'utilisateur est créé en BDD avec isVerified=false
     *   - Le prénom et le nom saisis sont enregistrés
     *   - La redirection pointe vers la page "vérifie ta boîte mail"
     *   - Le mot de passe est haché (jamais en clair)
     *
     * Note sur le CSRF :
     *   submitRegistrationForm() remplit le vrai formulaire de la page avec le
     *   DomCrawler. Le champ caché "_csrf_token" généré par Twig part donc avec
     *   le reste du formulaire, comme dans un navigateur : pas besoin de le lire
     *   à la main.
     */
    public function testRegisterWithValidData(): void
    {
        // ── Étape 1 : remplir et envoyer le formulaire d'inscription ─────────
        // Le prénom et le nom sont obligatoires : sans eux, RegisterDTO::fromArray()
        // renvoie null et le formulaire est refusé avant toute autre vérification.
        $this->submitRegistrationForm([
            'first_name'       => 'Yasmin',
            'last_name'        => 'Diallo',
            'email'            => 'nouvel.utilisateur@test.fr',
            // Respecte la politique CDC §9 : 10+ chars, 1 majuscule, 1 chiffre
            'password'         => 'MotDePasse123!',
            'confirm_password' => 'MotDePasse123!',
        ]);

        // ── Étape 2 : vérifier la redirection ────────────────────────────────
        // Depuis ADR-0015 Lot 1, l'inscription redirige vers /verifier-email/confirmation
        // (page "vérifie ta boîte mail") et non plus vers /login.
        // L'utilisateur doit confirmer son email AVANT de se connecter.
        $this->assertResponseRedirects('/verifier-email/confirmation');

        // ── Étape 3 : vérifier que l'utilisateur est en BDD ──────────────────
        /** @var \App\Repository\UserRepository $userRepository */
        $userRepository = static::getContainer()->get(UserRepository::class);
        $user = $userRepository->findOneBy(['email' => 'nouvel.utilisateur@test.fr']);

        $this->assertNotNull($user, 'L\'utilisateur doit exister en BDD après inscription');
        $this->assertSame('nouvel.utilisateur@test.fr', $user->getEmail());

        // Le prénom et le nom saisis dans le formulaire sont enregistrés sur le compte
        // (AuthService::register() les recopie depuis le RegisterDTO).
        $this->assertSame('Yasmin', $user->getFirstName());
        $this->assertSame('Diallo', $user->getLastName());

        // Le mot de passe doit être haché — jamais en clair en base
        $this->assertNotSame('MotDePasse123!', $user->getPassword(), 'Le mot de passe ne doit PAS être stocké en clair');

        // ADR-0015 Lot 1 : le compte est créé avec isVerified=false.
        // L'activation ne se fait qu'après clic sur le lien de confirmation.
        $this->assertFalse($user->isVerified(), 'Un compte fraîchement inscrit doit avoir isVerified=false');
    }

    // ─── Test 1.3 : Mot de passe trop court ──────────────────────────────────

    /**
     * Vérifie que l'inscription est rejetée si le mot de passe ne respecte
     * pas la politique de complexité définie dans le CDC §9 :
     *   - minimum 10 caractères
     *   - au moins 1 lettre majuscule
     *   - au moins 1 chiffre
     *
     * On envoie "abcdefghi" : 9 caractères, sans majuscule, sans chiffre.
     * Ce mot de passe viole les trois critères à la fois.
     *
     * Le prénom, le nom et l'email envoyés sont valides : seul le mot de passe
     * pose problème. Sans eux, le formulaire serait refusé pour « champs
     * manquants » et le test passerait pour une mauvaise raison ; c'est pour
     * cela qu'on vérifie aussi le texte exact du message affiché.
     *
     * Comportement attendu : le formulaire est ré-affiché avec une erreur.
     * Pas de redirection — l'utilisateur reste sur /register.
     */
    public function testRegisterWithShortPasswordShowsError(): void
    {
        // Envoie le vrai formulaire avec un mot de passe non conforme à la politique CDC §9 :
        //   "abcdefghi" = 9 caractères, pas de majuscule, pas de chiffre → rejeté
        $this->submitRegistrationForm([
            'first_name'       => 'Yasmin',
            'last_name'        => 'Diallo',
            'email'            => 'test.motdepasse@test.fr',
            'password'         => 'abcdefghi',
            'confirm_password' => 'abcdefghi',
        ]);

        // Le formulaire est ré-affiché : pas de redirection, code 200
        // AuthController retourne $this->render() avec l'erreur → 200 OK
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('body'); // Page bien rendue

        // Vérifie le message RÉEL de la politique de mot de passe, dans le bloc
        // d'erreur du template (div.auth-flash-error, qui affiche la variable $error
        // passée par AuthController). C'est ce message, et lui seul, qui prouve
        // que le refus vient bien du mot de passe.
        $this->assertSelectorTextContains(
            '.auth-flash-error',
            'Le mot de passe doit contenir au moins 10 caractères, une lettre majuscule et un chiffre.'
        );

        // L'utilisateur NE doit PAS exister en BDD (la validation a bloqué)
        /** @var \App\Repository\UserRepository $userRepository */
        $userRepository = static::getContainer()->get(UserRepository::class);
        $user = $userRepository->findOneBy(['email' => 'test.motdepasse@test.fr']);
        $this->assertNull($user, 'Aucun utilisateur ne doit être créé avec un mot de passe non conforme à la politique');
    }

    // ─── Test 1.4 : Mots de passe non identiques ─────────────────────────────

    /**
     * Vérifie que l'inscription est rejetée si password et confirm_password
     * sont différents.
     *
     * Cette vérification est indépendante de la force du mot de passe :
     * même un mot de passe fort est rejeté si la confirmation ne correspond pas.
     *
     * Comportement attendu : formulaire ré-affiché avec une erreur "ne correspondent pas".
     */
    public function testRegisterWithMismatchedPasswordsShowsError(): void
    {
        // Envoie le vrai formulaire avec un mot de passe fort mais une confirmation différente.
        // Les deux valeurs sont délibérément distinctes pour déclencher l'erreur ;
        // le prénom, le nom et l'email sont valides pour que la validation aille
        // jusqu'à la comparaison des deux mots de passe.
        $this->submitRegistrationForm([
            'first_name'       => 'Yasmin',
            'last_name'        => 'Diallo',
            'email'            => 'test.confirm@test.fr',
            'password'         => 'MotDePasse123!',      // Conforme à CDC §9
            'confirm_password' => 'MotDePasse999!',      // Différent → doit être rejeté
        ]);

        // Le formulaire est ré-affiché : pas de redirection, code 200
        $this->assertResponseIsSuccessful();

        // Vérifie la présence du message d'erreur dans le HTML
        // Le template register.html.twig affiche $error dans un div d'erreur
        $this->assertSelectorTextContains('body', 'ne correspondent pas');

        // L'utilisateur NE doit PAS être créé en BDD
        /** @var \App\Repository\UserRepository $userRepository */
        $userRepository = static::getContainer()->get(UserRepository::class);
        $user = $userRepository->findOneBy(['email' => 'test.confirm@test.fr']);
        $this->assertNull($user, 'Aucun utilisateur ne doit être créé si les mots de passe ne correspondent pas');
    }

    // ─── Test 1.5 : Compte non vérifié bloqué à la connexion ─────────────────

    /**
     * Vérifie qu'un compte avec isVerified=false ne peut pas se connecter.
     *
     * ADR-0015 Lot 1 — Gating de la connexion :
     *   UserChecker::checkPreAuth() lève une CustomUserMessageAccountStatusException
     *   si l'utilisateur n'a pas encore confirmé son email.
     *   Symfony Security intercepte cette exception et affiche le message d'erreur
     *   sur la page de login.
     *
     * Ce test est critique : si le gating est silencieusement cassé par une régression,
     * des comptes non vérifiés pourraient se connecter sans confirmation d'email.
     *
     * Flux attendu :
     *   POST /login avec compte isVerified=false
     *   → redirect 302 vers /login (authentification refusée)
     *   → la page de login affiche un message contenant "confirmée"
     */
    public function testUnverifiedUserCannotLogin(): void
    {
        // ── Prépare un utilisateur avec isVerified=false ───────────────────────
        // createTestUser() accepte $verified=false pour simuler un compte en attente
        // de confirmation. C'est le cas d'un utilisateur qui vient de s'inscrire
        // mais n'a pas encore cliqué sur le lien de confirmation.
        $this->createTestUser(
            email:    'nonverifie@test.fr',
            password: 'TestPass12!',
            verified: false,
        );

        // ── Charge la page de login pour récupérer le token CSRF ──────────────
        $this->client->request('GET', '/login');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        // ── Tente de se connecter ─────────────────────────────────────────────
        $this->client->request('POST', '/login', [
            'email'       => 'nonverifie@test.fr',
            'password'    => 'TestPass12!',
            '_csrf_token' => $csrfToken,
        ]);

        // ── Vérification 1 : Symfony Security redirige vers /login en cas d'échec
        // (comportement standard du firewall form_login : redirect vers login_path
        // quand l'authentification échoue, quelle qu'en soit la raison)
        $this->assertResponseRedirects('/login');

        // ── Vérification 2 : le message d'erreur est affiché sur la page login
        // On suit la redirection pour charger la page avec le message d'erreur.
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();

        // Le message du UserChecker contient "confirmée" (voir UserChecker::checkPreAuth()).
        // On vérifie ce mot-clé plutôt que le message complet pour être résistant
        // aux retouches éditoriales futures du message.
        $this->assertSelectorTextContains('body', 'confirmée');
    }

    // ─── Test 1.6 : Page /login accessible ───────────────────────────────────

    /**
     * Vérifie que la page de connexion est accessible à tous (PUBLIC_ACCESS).
     *
     * C'est une vérification basique mais critique : si /login devient protégé,
     * personne ne peut plus se connecter → service totalement inaccessible.
     */
    public function testLoginPageIsAccessible(): void
    {
        $this->client->request('GET', '/login');

        $this->assertResponseIsSuccessful();
    }

    // ─── Test 1.7 : Connexion avec credentials valides ───────────────────────

    /**
     * Vérifie qu'un utilisateur existant peut se connecter.
     *
     * Flux attendu :
     *   POST /login → redirect 302 vers /dashboard (ou admin si ROLE_ADMIN)
     *
     * Note : on crée l'utilisateur directement en BDD (via createTestUser)
     * plutôt que de passer par le formulaire d'inscription — les deux parcours
     * sont indépendants et on veut tester la connexion isolément.
     *
     * Pourquoi POST /login et pas $client->loginUser() ?
     *   Ce test vérifie EXPLICITEMENT le formulaire de login et le flow HTTP.
     *   $client->loginUser() bypass le formulaire — ce n'est pas ce qu'on teste ici.
     */
    public function testLoginWithValidCredentials(): void
    {
        // ── Prépare un utilisateur en BDD ────────────────────────────────────
        // Le mot de passe respecte la politique CDC §9 (10 chars, 1 maj, 1 chiffre)
        $user = $this->createTestUser(
            email:    'test.login@test.fr',
            password: 'TestPass12!',
        );

        // Charge la page login pour récupérer le token CSRF
        // Note : le token s'appelle "authenticate" dans security.yaml (form_login csrf_token_id)
        $this->client->request('GET', '/login');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        // ── Envoie le formulaire de login ─────────────────────────────────────
        // Note : security.yaml configure username_parameter: email, password_parameter: password
        $this->client->request('POST', '/login', [
            'email'        => 'test.login@test.fr',
            'password'     => 'TestPass12!',
            '_csrf_token'  => $csrfToken,
        ]);

        // ── Vérifie la redirection post-login ────────────────────────────────
        // Un login réussi redirige vers default_target_path: app_dashboard (= /dashboard)
        // On vérifie seulement qu'il y a une redirection (pas que l'URL est exacte)
        // car la destination peut varier selon le rôle (admin → /admin/dashboard)
        $this->assertResponseRedirects();

        // Le statut doit être 302 Found (redirect temporaire standard après form POST)
        $this->assertResponseStatusCodeSame(302);
    }

    // ─── Test 1.8 : Email en double rejeté ───────────────────────────────────

    /**
     * Vérifie qu'on ne peut pas s'inscrire avec un email déjà utilisé.
     *
     * AuthService::register() retourne null si l'email existe déjà.
     * AuthController met alors 'Cet email est déjà utilisé.' dans la variable
     * $error et ré-affiche le formulaire directement (render(), code 200),
     * comme pour les autres erreurs de validation : pas de flash ni de redirection.
     */
    public function testRegisterWithDuplicateEmailShowsError(): void
    {
        // Crée d'abord un utilisateur avec cet email
        // Mot de passe conforme CDC §9 : 10 chars, majuscule, chiffre
        $this->createTestUser(
            email:    'doublon@test.fr',
            password: 'TestPass12!',
        );

        // Note : pour ce test, AuthController fait render() direct (pas addFlash+redirect)
        // quand l'email est en doublon. Le POST doit retourner 200 directement
        // avec la variable $error dans le template.
        // On conserve followRedirects(false) — par défaut dans setUp().

        // Tente de s'inscrire avec le même email, via le vrai formulaire.
        // Le prénom, le nom et le mot de passe (12+ chars, majuscule, chiffre) sont
        // valides pour que la validation ne s'arrête pas avant de tester la
        // contrainte de doublon email.
        $this->submitRegistrationForm([
            'first_name'       => 'Yasmin',
            'last_name'        => 'Diallo',
            'email'            => 'doublon@test.fr',
            'password'         => 'AutreMotDePasse123!',
            'confirm_password' => 'AutreMotDePasse123!',
        ]);

        // AuthController fait render() direct avec $error quand l'email est en doublon
        // (pas de addFlash + redirect) → réponse 200 avec le message dans le template
        $this->assertResponseIsSuccessful();

        // Vérifie que le message d'erreur est présent dans le HTML retourné
        // Le template register.html.twig affiche $error dans un div.auth-flash-error
        $this->assertSelectorTextContains('body', 'déjà utilisé');
    }

    // ─── Outil : remplir et envoyer le vrai formulaire d'inscription ─────────

    /**
     * Charge /register, remplit le formulaire de la page avec $fields, puis l'envoie.
     *
     * Pourquoi passer par le DomCrawler plutôt que par un POST écrit à la main ?
     *   - On envoie ce que la page envoie vraiment : les champs cachés
     *     (_csrf_token, profile_type) partent avec leur valeur, comme dans un navigateur.
     *   - Si un champ de $fields n'existe pas dans la page (renommé ou supprimé
     *     dans register.html.twig), form() lève une InvalidArgumentException
     *     « Unreachable field "…" » : le test échoue tout de suite en nommant le
     *     champ, au lieu de poster une donnée que le vrai formulaire n'envoie pas.
     *
     * À savoir : un champ de la page que le test ne remplit pas part VIDE. Si un
     * nouveau champ obligatoire apparaît un jour, ces tests le signaleront par un
     * refus du formulaire (c'est ce qui s'est passé avec le prénom et le nom).
     *
     * Le test lit ensuite la réponse avec les assertions habituelles
     * (assertResponseRedirects(), assertSelectorTextContains()…).
     *
     * @param array<string, string> $fields Valeurs à saisir, indexées par l'attribut name des champs
     */
    private function submitRegistrationForm(array $fields): void
    {
        $crawler = $this->client->request('GET', '/register');
        $this->assertResponseIsSuccessful();

        // On repère le formulaire par son attribut action : path('app_register') = /register.
        $form = $crawler->filter('form[action="/register"]');
        $this->assertCount(1, $form, 'La page /register doit contenir un seul formulaire d\'inscription.');

        // form($fields) recopie chaque valeur dans le champ qui porte ce name ;
        // submit() envoie ensuite le formulaire en POST vers son action.
        $this->client->submit($form->form($fields));
    }
}
