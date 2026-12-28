<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * AdminUserCreationTest : création d'un compte par un admin (page admin « Utilisateurs »).
 *
 * Contexte : le formulaire de /admin/users n'envoyait que l'email, le mot de passe
 * et la case admin, alors que RegisterDTO exige aussi prénom, nom et confirmation.
 * Chaque tentative échouait donc avec « Email et mot de passe sont obligatoires. »
 *
 * Pourquoi remplir le VRAI formulaire (DomCrawler) au lieu d'envoyer un tableau ?
 *   C'est précisément un décalage entre les champs du gabarit Twig et ceux attendus
 *   par le contrôleur qui cassait la création. Avec $form['first_name'] = ...,
 *   DomCrawler lève une exception si le champ n'existe pas dans la page : le test
 *   échouerait si ce décalage revenait. Un POST « à la main » ne le verrait pas.
 *
 * Scénarios testés :
 *   1. Le formulaire annonce la vraie règle du mot de passe (10 caractères, 1 majuscule, 1 chiffre)
 *   2. Création d'un compte artiste : ROLE_ARTIST seul, déjà confirmé, connexion immédiate
 *   3. Case « administrateur » cochée : ROLE_ARTIST + ROLE_ADMIN (ADR-0029)
 *   4. Prénom et nom manquants : refus avec le bon message
 *   5. Mot de passe trop faible : refus avec la règle complète
 *   6. Confirmation différente : refus
 *   7. Email déjà utilisé : refus
 *   8. Jeton CSRF invalide : refus
 *   9. Un compte non admin ne peut pas créer de compte (403)
 *  10. Un champ profile_type ajouté à la requête est ignoré : le compte reste
 *      artiste (ADR-0044 : un compte structure passe par sa demande)
 */
class AdminUserCreationTest extends AbstractE2ETestCase
{
    /** Mot de passe conforme à la politique (PasswordStrengthTrait, CDC §9). */
    private const VALID_PASSWORD = 'MotDePasse123';

    /**
     * Base vide avant chaque test : évite les conflits sur la contrainte UNIQUE
     * users.email et permet de compter les comptes de façon fiable.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();
    }

    // ─── Test 1 : la règle affichée est la vraie règle ───────────────────────

    /**
     * Le formulaire doit annoncer la règle réellement vérifiée par
     * PasswordStrengthTrait, et pas seulement la longueur (ancien texte :
     * « min. 10 caractères », alors que la majuscule et le chiffre sont exigés).
     */
    public function testFormShowsTheRealPasswordRule(): void
    {
        $this->openUsersPageAsAdmin();

        // L'attribut minlength du navigateur correspond à la longueur minimale du trait
        $this->assertSelectorExists('#create-panel input[name="password"][minlength="10"]');
        $this->assertSelectorExists('#create-panel input[name="confirm_password"]');

        // Même texte que le formulaire d'inscription public
        $this->assertSelectorTextContains('#new_password_hint', '10 caractères minimum, 1 majuscule, 1 chiffre');
    }

    // ─── Test 2 : création d'un compte artiste ───────────────────────────────

    /**
     * Parcours complet : l'admin crée le compte, puis la personne se connecte
     * tout de suite avec le mot de passe transmis.
     *
     * Points vérifiés :
     *   - redirection vers la liste + message de succès
     *   - prénom et nom enregistrés, mot de passe haché (jamais en clair)
     *   - ROLE_ARTIST seul (ADR-0029), pas ROLE_ADMIN
     *   - compte confirmé d'office (décision de Gaëlle du 21/12/2026)
     *   - connexion réelle par le formulaire /login acceptée par UserChecker
     */
    public function testAdminCreatesArtistAccountThatCanLogInRightAway(): void
    {
        $form = $this->openUsersPageAsAdmin();
        $this->fillCreationForm($form, email: 'awa.diop@test.fr');
        $this->client->submit($form);

        // ── Retour sur la liste avec un message de succès ────────────────────
        $this->assertResponseRedirects('/admin/users');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--success', 'awa.diop@test.fr');
        $this->assertSelectorTextContains('.flash--success', 'déjà confirmé');

        // ── Le compte en base ────────────────────────────────────────────────
        $user = $this->findUser('awa.diop@test.fr');
        $this->assertNotNull($user, 'Le compte doit exister après la création par l\'admin');
        $this->assertSame('Awa', $user->getFirstName());
        $this->assertSame('Diop', $user->getLastName());

        // Mot de passe haché : différent du texte saisi, mais reconnu par le hacheur
        $this->assertNotSame(self::VALID_PASSWORD, $user->getPassword());
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->assertTrue($hasher->isPasswordValid($user, self::VALID_PASSWORD));

        // ADR-0029 : artiste dès la création, sans rôle admin (case non cochée)
        $this->assertContains('ROLE_ARTIST', $user->getRoles());
        $this->assertNotContains('ROLE_ADMIN', $user->getRoles());

        // Compte confirmé d'office : sans cela, UserChecker bloquerait la connexion
        $this->assertTrue($user->isVerified(), 'Un compte créé par un admin doit être déjà confirmé');

        // ── La personne se connecte tout de suite ────────────────────────────
        // restart() vide les cookies : on n'est plus connecté en tant qu'admin.
        $this->client->restart();
        $this->client->request('GET', '/login');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        // security.yaml : username_parameter = email, password_parameter = password
        $this->client->request('POST', '/login', [
            'email'       => 'awa.diop@test.fr',
            'password'    => self::VALID_PASSWORD,
            '_csrf_token' => $csrfToken,
        ]);

        // Connexion réussie → tableau de bord (LoginSuccessHandler, cas par défaut).
        // Une connexion refusée (compte non confirmé par exemple) renverrait vers /login.
        $this->assertResponseRedirects('/dashboard');
    }

    // ─── Test 3 : case « administrateur » cochée ─────────────────────────────

    /**
     * ADR-0029 : le compte garde ROLE_ARTIST et reçoit ROLE_ADMIN EN PLUS, pour
     * qu'un admin rétrogradé plus tard redevienne artiste (jamais « user seul »).
     */
    public function testTickedBoxGivesAdminRoleOnTopOfArtistRole(): void
    {
        $form = $this->openUsersPageAsAdmin();
        $this->fillCreationForm($form, email: 'nouvelle.admin@test.fr');

        // assertInstanceOf vérifie que le champ est bien une case à cocher
        // (et indique son type exact à l'éditeur pour l'appel tick()).
        $isAdminBox = $form['is_admin'];
        $this->assertInstanceOf(ChoiceFormField::class, $isAdminBox);
        $isAdminBox->tick();

        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/users');

        $user = $this->findUser('nouvelle.admin@test.fr');
        $this->assertNotNull($user);
        $this->assertContains('ROLE_ARTIST', $user->getRoles());
        $this->assertContains('ROLE_ADMIN', $user->getRoles());
        $this->assertTrue($user->isVerified());
    }

    // ─── Tests 4 à 8 : refus, avec le bon message et sans rien créer ─────────

    /**
     * Sans prénom ni nom, RegisterDTO::fromArray() renvoie null : le message doit
     * nommer tous les champs obligatoires (l'ancien ne citait que l'email et le
     * mot de passe, qui étaient pourtant remplis).
     */
    public function testMissingNamesAreRejected(): void
    {
        $form = $this->openUsersPageAsAdmin();
        $this->fillCreationForm($form, email: 'sans.nom@test.fr', firstName: '', lastName: '');

        $this->assertRejectedWith($form, 'Le prénom, le nom, l\'email, le mot de passe et sa confirmation sont obligatoires.');
    }

    /**
     * 10 caractères mais ni majuscule ni chiffre : refusé par PasswordStrengthTrait.
     * Le message doit donner la règle complète (l'ancien parlait de « 8 caractères »).
     */
    public function testWeakPasswordIsRejectedWithTheFullRule(): void
    {
        $form = $this->openUsersPageAsAdmin();
        $this->fillCreationForm($form, email: 'mot.de.passe.faible@test.fr', password: 'motdepasse', confirmPassword: 'motdepasse');

        $this->assertRejectedWith($form, 'Le mot de passe doit contenir au moins 10 caractères, une lettre majuscule et un chiffre.');
    }

    /**
     * Un mot de passe fort mais une confirmation différente : refusé, pour ne pas
     * créer un compte avec un mot de passe que l'admin aurait mal tapé.
     */
    public function testMismatchedConfirmationIsRejected(): void
    {
        $form = $this->openUsersPageAsAdmin();
        $this->fillCreationForm($form, email: 'confirmation@test.fr', confirmPassword: 'MotDePasse999');

        $this->assertRejectedWith($form, 'Les mots de passe ne correspondent pas.');
    }

    /**
     * Email déjà pris : AuthService::createByAdmin() renvoie null, aucun doublon.
     */
    public function testDuplicateEmailIsRejected(): void
    {
        $this->createArtistUser('deja.inscrite@test.fr');

        $form = $this->openUsersPageAsAdmin();
        $this->fillCreationForm($form, email: 'deja.inscrite@test.fr');

        // 2 comptes avant (l'admin + l'artiste) et 2 après : rien de créé.
        $this->assertRejectedWith($form, 'Un compte existe déjà avec l\'email "deja.inscrite@test.fr".', expectedUserCount: 2);
    }

    /**
     * Jeton CSRF invalide : refus avant toute lecture des champs.
     */
    public function testInvalidCsrfTokenIsRejected(): void
    {
        $form = $this->openUsersPageAsAdmin();
        $this->fillCreationForm($form, email: 'csrf@test.fr');
        $form['_token'] = 'jeton-invalide';

        $this->assertRejectedWith($form, 'Token de sécurité invalide.');
    }

    // ─── Test 9 : réservé aux admins ─────────────────────────────────────────

    /**
     * Un artiste connecté qui envoie le formulaire est refusé (403) par la règle
     * ^/admin de security.yaml et par #[IsGranted('ROLE_ADMIN')] sur le contrôleur.
     */
    public function testNonAdminCannotCreateAccount(): void
    {
        $this->loginAs($this->createArtistUser('artiste@test.fr'));

        $this->client->request('POST', '/admin/users', [
            'first_name'       => 'Intrus',
            'last_name'        => 'Test',
            'email'            => 'intrus@test.fr',
            'password'         => self::VALID_PASSWORD,
            'confirm_password' => self::VALID_PASSWORD,
        ]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertNull($this->findUser('intrus@test.fr'));
    }

    // ─── Test 10 : pas de compte structure depuis ce formulaire (ADR-0044) ───

    /**
     * Le formulaire admin ne propose pas le choix « Structure » de l'inscription :
     * un champ profile_type ajouté à la requête est ignoré. Le compte reste artiste,
     * sans la date du choix « Structure » ; un compte structure passe par sa demande
     * et la décision de l'équipe.
     */
    public function testProfileTypeFieldIsIgnoredAccountStaysArtist(): void
    {
        $form = $this->openUsersPageAsAdmin();
        $this->fillCreationForm($form, email: 'pas.structure@test.fr');

        $this->client->request('POST', $form->getUri(), ['profile_type' => 'organisation'] + $form->getPhpValues());
        $this->assertResponseRedirects('/admin/users');

        $user = $this->findUser('pas.structure@test.fr');
        $this->assertNotNull($user);
        $this->assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        $this->assertNull($user->getStructureRequestedAt());
        $this->assertTrue($user->isVerified());
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Se connecte en admin, ouvre /admin/users et renvoie le formulaire de création.
     *
     * Le formulaire est ciblé par son panneau (#create-panel) : la page contient
     * d'autres formulaires (rôle admin, suppression...) avec leur propre jeton.
     */
    private function openUsersPageAsAdmin(): Form
    {
        $this->loginAs($this->createAdminUser());

        $crawler = $this->client->request('GET', '/admin/users');
        $this->assertResponseIsSuccessful();

        return $crawler->filter('#create-panel form')->form();
    }

    /**
     * Remplit le formulaire de création. Valeurs valides par défaut : chaque test
     * ne change que le champ qu'il veut mettre en défaut.
     */
    private function fillCreationForm(
        Form $form,
        string $email,
        string $firstName = 'Awa',
        string $lastName = 'Diop',
        string $password = self::VALID_PASSWORD,
        ?string $confirmPassword = null,
    ): void {
        $form['first_name']       = $firstName;
        $form['last_name']        = $lastName;
        $form['email']            = $email;
        $form['password']         = $password;
        $form['confirm_password'] = $confirmPassword ?? $password;
    }

    /**
     * Envoie le formulaire et vérifie le refus : retour sur la liste, message
     * d'erreur attendu, et aucun compte créé (on ne compte que les comptes
     * existant avant l'envoi : l'admin, plus ceux créés par le test).
     */
    private function assertRejectedWith(Form $form, string $expectedMessage, int $expectedUserCount = 1): void
    {
        $this->client->submit($form);

        $this->assertResponseRedirects('/admin/users');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--error', $expectedMessage);

        $userRepository = static::getContainer()->get(UserRepository::class);
        $this->assertSame($expectedUserCount, $userRepository->count([]), 'Aucun compte ne doit être créé quand le formulaire est refusé');
    }

    /**
     * Relit un compte en base avec le container du DERNIER kernel démarré.
     * (Le client redémarre le kernel entre deux requêtes : on ne réutilise donc
     * pas un repository obtenu avant les requêtes.)
     */
    private function findUser(string $email): ?User
    {
        return static::getContainer()->get(UserRepository::class)->findOneBy(['email' => $email]);
    }
}
