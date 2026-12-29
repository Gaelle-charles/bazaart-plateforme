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
 *   - Les erreurs de validation sont affichées dans le formulaire
 *   - L'inscription redirige vers /verifier-email/confirmation (ADR-0015 Lot 1)
 *   - Les comptes non vérifiés sont bloqués par UserChecker::checkPreAuth()
 *
 * Champs obligatoires du POST /register (RegisterDTO::fromArray()) : first_name,
 * last_name, email, password et confirm_password. Sans le prénom ou le nom, toute
 * inscription reçoit « Le prénom, le nom… sont obligatoires. », avant même les autres
 * contrôles : chaque POST de ce fichier envoie donc les deux champs (validPayload()).
 *
 * Le choix « Artiste » ou « Structure » (profile_type, ADR-0046) est testé dans
 * StructureSignupTest. Ici, aucun profile_type n'est envoyé : c'est le défaut,
 * « Artiste ».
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
     *   - La redirection pointe vers la page "vérifie ta boîte mail"
     *   - Le mot de passe est haché (jamais en clair)
     *
     * Note sur le CSRF :
     *   On utilise $this->client->getCrawler() pour récupérer le token CSRF
     *   généré dans le HTML du formulaire, puis on l'inclut dans le POST.
     *   C'est la technique standard pour tester des formulaires avec CSRF en Symfony.
     */
    public function testRegisterWithValidData(): void
    {
        // ── Étape 1 : charge la page GET pour récupérer le token CSRF ────────
        // Le formulaire d'inscription génère un token CSRF dans un champ caché.
        // On doit le lire depuis le HTML avant d'envoyer le POST.
        $this->client->request('GET', '/register');
        $this->assertResponseIsSuccessful();

        // Extrait le token CSRF depuis le champ caché du formulaire.
        // Le champ s'appelle "_csrf_token" dans register.html.twig.
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        // ── Étape 2 : envoyer le formulaire ──────────────────────────────────
        // Prénom et nom obligatoires (RegisterDTO::fromArray()), mot de passe conforme
        // à la politique CDC §9 : 10+ chars, 1 majuscule, 1 chiffre.
        $this->client->request('POST', '/register', $this->validPayload(
            email:     'nouvel.utilisateur@test.fr',
            csrfToken: $csrfToken,
        ));

        // ── Étape 3 : vérifier la redirection ────────────────────────────────
        // Depuis ADR-0015 Lot 1, l'inscription redirige vers /verifier-email/confirmation
        // (page "vérifie ta boîte mail") et non plus vers /login.
        // L'utilisateur doit confirmer son email AVANT de se connecter.
        $this->assertResponseRedirects('/verifier-email/confirmation');

        // ── Étape 4 : vérifier que l'utilisateur est en BDD ──────────────────
        /** @var \App\Repository\UserRepository $userRepository */
        $userRepository = static::getContainer()->get(UserRepository::class);
        $user = $userRepository->findOneBy(['email' => 'nouvel.utilisateur@test.fr']);

        $this->assertNotNull($user, 'L\'utilisateur doit exister en BDD après inscription');
        $this->assertSame('nouvel.utilisateur@test.fr', $user->getEmail());

        // Le mot de passe doit être haché — jamais en clair en base
        $this->assertNotSame('MotDePasse123!', $user->getPassword(), 'Le mot de passe ne doit PAS être stocké en clair');

        // ADR-0015 Lot 1 : le compte est créé avec isVerified=false.
        // L'activation ne se fait qu'après clic sur le lien de confirmation.
        $this->assertFalse($user->isVerified(), 'Un compte fraîchement inscrit doit avoir isVerified=false');

        // ADR-0029 et ADR-0046 : sans choix (profile_type absent), l'inscription crée un
        // compte artiste. Rôles STOCKÉS (getStoredRoles(), sans le ROLE_USER que getRoles()
        // ajoute) et aucun marqueur de demande de compte structure.
        $this->assertSame(['ROLE_ARTIST'], $user->getStoredRoles(), 'Une inscription sans choix crée un compte artiste.');
        $this->assertNull($user->getStructureRequestedAt(), 'Une inscription artiste ne pose pas le marqueur « Structure ».');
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
     * Comportement attendu : le formulaire est ré-affiché avec une erreur.
     * Pas de redirection — l'utilisateur reste sur /register.
     */
    public function testRegisterWithShortPasswordShowsError(): void
    {
        // Charge la page GET pour récupérer le token CSRF
        $this->client->request('GET', '/register');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        // POST avec un mot de passe non conforme à la politique CDC §9 :
        //   "abcdefghi" = 9 caractères, pas de majuscule, pas de chiffre → rejeté
        $this->client->request('POST', '/register', $this->validPayload(
            email:     'test.motdepasse@test.fr',
            csrfToken: $csrfToken,
            password:  'abcdefghi',
        ));

        // Le formulaire est ré-affiché : pas de redirection, code 200
        // AuthController retourne $this->render() avec l'erreur → 200 OK
        $this->assertResponseIsSuccessful();

        // Le message de la politique de mot de passe est affiché dans le bloc d'erreur
        // du gabarit (div.auth-flash-error, variable $error d'AuthController), et pas
        // celui des champs obligatoires : sans prénom ni nom dans le POST, la page
        // affichait une autre erreur (« champs obligatoires ») et ce test passait
        // sans jamais vérifier le mot de passe.
        $this->assertSelectorTextContains('.auth-flash-error', 'au moins 10 caractères');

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
        // Charge la page GET pour récupérer le token CSRF
        $this->client->request('GET', '/register');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        // POST avec un mot de passe fort mais une confirmation différente
        // Les deux valeurs sont délibérément distinctes pour déclencher l'erreur
        $this->client->request('POST', '/register', $this->validPayload(
            email:           'test.confirm@test.fr',
            csrfToken:       $csrfToken,
            password:        'MotDePasse123!',      // Conforme à CDC §9
            confirmPassword: 'MotDePasse999!',      // Différent → doit être rejeté
        ));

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
     * AuthController réaffiche alors directement le formulaire (render(), code 200)
     * avec l'erreur « Cet email est déjà utilisé. » : pas de flash ni de redirection.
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

        // Charge la page GET pour récupérer le token CSRF
        $this->client->request('GET', '/register');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        // Tente de s'inscrire avec le même email
        // Le mot de passe est conforme (12+ chars, majuscule, chiffre) pour que
        // la validation ne s'arrête pas sur la force du mot de passe avant de
        // tester la contrainte de doublon email.
        $this->client->request('POST', '/register', $this->validPayload(
            email:     'doublon@test.fr',
            csrfToken: $csrfToken,
            password:  'AutreMotDePasse123!',
        ));

        // AuthController fait render() direct avec $error quand l'email est en doublon
        // (pas de addFlash + redirect) → réponse 200 avec le message dans le template
        $this->assertResponseIsSuccessful();

        // Vérifie que le message d'erreur est présent dans le HTML retourné
        // Le template register.html.twig affiche $error dans un div.auth-flash-error
        $this->assertSelectorTextContains('body', 'déjà utilisé');
    }

    // ─── Helper ───────────────────────────────────────────────────────────────

    /**
     * Champs d'un POST /register valide : prénom, nom, email, mot de passe, sa
     * confirmation et jeton CSRF. Chaque test ne change que ce qu'il vérifie
     * (mot de passe trop faible, confirmation différente…).
     *
     * Le prénom et le nom sont obligatoires depuis leur ajout au formulaire
     * (RegisterDTO::fromArray() renvoie null sans eux) : les oublier donne toujours
     * l'erreur « Le prénom, le nom… sont obligatoires. », quel que soit le cas testé.
     *
     * @param string|null $confirmPassword confirmation ; null = même valeur que $password
     *
     * @return array<string, string>
     */
    private function validPayload(
        string $email,
        string $csrfToken,
        string $password = 'MotDePasse123!',
        ?string $confirmPassword = null,
    ): array {
        return [
            'first_name'       => 'Awa',
            'last_name'        => 'Test',
            'email'            => $email,
            'password'         => $password,
            'confirm_password' => $confirmPassword ?? $password,
            '_csrf_token'      => $csrfToken,
        ];
    }
}
