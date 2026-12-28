<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\GoogleAuthenticator;
use App\Service\MatchingFormSessionService;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use League\OAuth2\Client\Provider\GoogleUser;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * EmailCaseInsensitiveTest — une adresse retrouve son compte, majuscules ou pas (ADR-0044).
 *
 * Le bug corrigé :
 *   « Mot de passe oublié » mettait l'adresse saisie en minuscules, puis cherchait
 *   le compte à l'identique. Or l'inscription enregistre l'adresse telle qu'elle a
 *   été tapée : une personne inscrite en « Alice.Martin@Exemple.fr » ne recevait
 *   jamais l'email de réinitialisation, et la page lui donnait la même réponse
 *   neutre que d'habitude, sans qu'elle puisse savoir pourquoi.
 *   Les autres recherches (connexion, renvoi du lien de confirmation, connexion
 *   Google, contrôle des doublons à l'inscription) comparaient aussi à l'identique.
 *   La connexion Google, par exemple, créait un deuxième compte, vide.
 *
 * Scénarios testés :
 *   1. Un compte inscrit avec des majuscules reçoit l'email de réinitialisation,
 *      que l'adresse soit retapée à l'identique, en minuscules ou en majuscules.
 *   2. Après la réinitialisation, la connexion accepte l'adresse tapée autrement.
 *   3. L'inscription refuse une adresse qui ne diffère d'un compte que par la casse.
 *   4. Le renvoi du lien de confirmation retrouve le compte, et toutes les variantes
 *      de l'adresse partagent le même compteur de renvois.
 *   5. La connexion Google retrouve le compte écrit avec des majuscules, sans en
 *      créer un deuxième.
 *   6. Avec deux comptes qui ne diffèrent que par la casse (doublons d'avant la
 *      correction), la recherche garde celui écrit exactement comme la saisie.
 *
 * Note sur les emails : en test, MAILER_DSN=null://null n'envoie rien, mais Symfony
 * garde la trace des emails de la DERNIÈRE requête : assertEmailCount() doit donc être
 * appelé juste après le POST, avant toute autre requête.
 */
class EmailCaseInsensitiveTest extends AbstractE2ETestCase
{
    /** Adresse telle que la personne la tape à l'inscription, avec des majuscules. */
    private const REGISTERED_EMAIL = 'Alice.Martin@Exemple.fr';

    /** Conforme à la politique de mot de passe (10 caractères, 1 majuscule, 1 chiffre). */
    private const PASSWORD = 'TestPass12!';

    protected function setUp(): void
    {
        parent::setUp();

        // Base propre : chaque test crée ses comptes, et users.email est UNIQUE.
        $this->purgeDatabase();
    }

    // ─── Test 1 : « Mot de passe oublié », quelle que soit la casse tapée ────

    /**
     * Trois façons de retaper l'adresse d'un compte inscrit en « Alice.Martin@Exemple.fr ».
     *
     * @return array<string, array{string}>
     */
    public static function typedEmailProvider(): array
    {
        return [
            // Le cas du bug signalé : même saisie qu'à l'inscription, mais le
            // contrôleur la mettait en minuscules avant de chercher le compte.
            'adresse retapée à l\'identique' => ['Alice.Martin@Exemple.fr'],
            'adresse retapée en minuscules'  => ['alice.martin@exemple.fr'],
            'adresse retapée en majuscules'  => ['ALICE.MARTIN@EXEMPLE.FR'],
        ];
    }

    #[DataProvider('typedEmailProvider')]
    public function testForgotPasswordFindsAccountRegisteredWithCapitals(string $typedEmail): void
    {
        // ── Inscription par le vrai formulaire, adresse avec des majuscules ──
        $this->register(self::REGISTERED_EMAIL);
        $this->assertResponseRedirects('/verifier-email/confirmation');

        // L'inscription garde l'adresse telle qu'elle a été tapée.
        $this->assertNotNull(
            $this->userRepository()->findOneBy(['email' => self::REGISTERED_EMAIL]),
            'L\'inscription doit enregistrer l\'adresse telle qu\'elle a été tapée.'
        );

        // ── Demande de réinitialisation ─────────────────────────────────────
        $this->requestPasswordReset($typedEmail);

        // Un email de réinitialisation est parti, à l'adresse ENREGISTRÉE
        // (comparaison exacte), et non à la variante tapée dans le formulaire.
        $this->assertEmailCount(1, null, 'Email de réinitialisation pour la saisie « ' . $typedEmail . ' »');
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailAddressContains($email, 'to', self::REGISTERED_EMAIL);
        $this->assertEmailSubjectContains($email, 'Réinitialisation de votre mot de passe');

        // La page affiche son message neutre habituel (pas de redirection).
        $this->assertResponseIsSuccessful();
    }

    // ─── Test 2 : réinitialiser, puis se connecter en tapant autrement ───────

    /**
     * Le parcours complet de la personne bloquée. Il vérifie aussi la connexion :
     * une recherche sans casse limitée à la réinitialisation l'aurait laissée
     * changer son mot de passe, puis refusée à la connexion avec la même saisie.
     */
    public function testResetThenLoginWithAddressTypedDifferently(): void
    {
        $this->createTestUser(email: self::REGISTERED_EMAIL, password: self::PASSWORD);

        // ── 1. Demande de réinitialisation, adresse tapée en minuscules ──────
        $this->requestPasswordReset('alice.martin@exemple.fr');
        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertInstanceOf(TemplatedEmail::class, $email);

        // ── 2. Le lien de l'email ────────────────────────────────────────────
        // Lu dans la version texte : Symfony vide le contexte d'un TemplatedEmail
        // dès qu'il est rendu (même méthode que EmailVerificationResendTest).
        $this->assertSame(
            1,
            preg_match('#https?://\S+/reinitialiser-mot-de-passe/[a-f0-9]{64}#', (string) $email->getTextBody(), $matches),
            'Le lien de réinitialisation doit figurer dans la version texte de l\'email.'
        );
        $resetPath = (string) parse_url($matches[0], PHP_URL_PATH);

        // ── 3. Choix du nouveau mot de passe ─────────────────────────────────
        $this->client->request('GET', $resetPath);
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', $resetPath, [
            'password'         => 'NouveauPass34!',
            'confirm_password' => 'NouveauPass34!',
            '_csrf_token'      => $csrfToken,
        ]);
        $this->assertResponseRedirects('/login');

        // ── 4. Connexion ─────────────────────────────────────────────────────
        // Témoin : l'ancien mot de passe est refusé (retour sur /login). Cela
        // montre aussi que la vérification de l'étape suivante distingue bien
        // une connexion acceptée d'une connexion refusée.
        $this->login('alice.martin@exemple.fr', self::PASSWORD);
        $this->assertSame('/login', $this->redirectPath(), 'L\'ancien mot de passe doit être refusé.');

        // Nouveau mot de passe, adresse tapée en majuscules : connexion acceptée.
        $this->login('ALICE.MARTIN@EXEMPLE.FR', 'NouveauPass34!');
        $this->assertNotSame(
            '/login',
            $this->redirectPath(),
            'La connexion doit accepter l\'adresse, même tapée avec d\'autres majuscules qu\'à l\'inscription.'
        );
    }

    // ─── Test 3 : pas de deuxième compte pour la même adresse ────────────────

    public function testRegistrationRefusesAddressDifferingOnlyByCase(): void
    {
        $this->createTestUser(email: self::REGISTERED_EMAIL, password: self::PASSWORD);

        $this->register('alice.martin@exemple.fr');

        // Même réponse qu'un doublon exact (RegistrationTest) : formulaire ré-affiché
        // avec l'erreur, et toujours un seul compte en base.
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'déjà utilisé');
        $this->assertSame(1, $this->userRepository()->count([]));
    }

    // ─── Test 4 : renvoi du lien de confirmation ─────────────────────────────

    public function testResendConfirmationFindsAccountAndSharesOneCounter(): void
    {
        $this->createTestUser(email: self::REGISTERED_EMAIL, password: self::PASSWORD, verified: false);

        // Le compteur vit dans Redis, qui le garde d'un test (et d'une exécution)
        // à l'autre : on le remet à zéro, puis on note les renvois disponibles.
        $this->resendLimiter()->create('alice.martin@exemple.fr')->reset();
        $before = $this->resendLimiter()->create('alice.martin@exemple.fr')->consume(0)->getRemainingTokens();

        foreach (['alice.martin@exemple.fr', 'ALICE.MARTIN@EXEMPLE.FR'] as $typedEmail) {
            $this->client->request('GET', '/verifier-email/confirmation');
            $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

            $this->client->request('POST', '/verifier-email/renvoyer', [
                'email'       => $typedEmail,
                '_csrf_token' => $csrfToken,
            ]);

            // Le compte est retrouvé : le lien part, à l'adresse enregistrée.
            $this->assertEmailCount(1, null, 'Renvoi du lien pour la saisie « ' . $typedEmail . ' »');
            $email = $this->getMailerMessage();
            $this->assertNotNull($email);
            $this->assertEmailAddressContains($email, 'to', self::REGISTERED_EMAIL);
        }

        // Les deux variantes ont consommé le MÊME compteur (clé en minuscules).
        // Sinon, changer une majuscule suffirait à dépasser la limite de 3 renvois.
        $after = $this->resendLimiter()->create('alice.martin@exemple.fr')->consume(0)->getRemainingTokens();
        $this->assertSame(2, $before - $after, 'Les deux renvois doivent être comptés sur la même clé.');
    }

    // ─── Test 5 : connexion Google ───────────────────────────────────────────

    /**
     * Google renvoie en général l'adresse en minuscules. Avant la correction, la
     * personne inscrite par le formulaire en « Alice.Martin@gmail.com » se
     * retrouvait connectée à un DEUXIÈME compte, vide, créé à la volée.
     *
     * Pas de vrai appel à Google : le client OAuth est remplacé par un bouchon
     * (stub) qui renvoie un jeton et une adresse factices. Le reste est le vrai
     * GoogleAuthenticator, avec la vraie base de test.
     */
    public function testGoogleLoginReusesAccountWrittenWithCapitals(): void
    {
        $existing = $this->createTestUser(email: 'Alice.Martin@gmail.com', password: self::PASSWORD);

        $passport = $this->googleAuthenticatorReturning('alice.martin@gmail.com')
            ->authenticate(new Request());

        // getUser() exécute la recherche du compte (le « user loader » du badge).
        $user = $passport->getUser();
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame($existing->getId(), $user->getId(), 'Google doit retrouver le compte existant.');
        $this->assertSame(1, $this->userRepository()->count([]), 'Aucun deuxième compte ne doit être créé.');
    }

    // ─── Test 6 : doublons d'avant la correction ─────────────────────────────

    /**
     * La colonne email est UNIQUE, mais PostgreSQL tient compte de la casse :
     * « Alice.Martin@gmail.com » et « alice.martin@gmail.com » ont pu être créés
     * tous les deux avant la correction (par la connexion Google, par exemple).
     */
    public function testWithDuplicatesTheExactSpellingWins(): void
    {
        $withCapitals = $this->createTestUser(email: 'Alice.Martin@gmail.com', password: self::PASSWORD);
        $lowercase    = $this->createTestUser(email: 'alice.martin@gmail.com', password: self::PASSWORD);

        $repository = $this->userRepository();

        // Saisie identique à l'un des deux comptes : c'est celui-là.
        $this->assertSame($lowercase->getId(), $repository->findOneByEmailIgnoringCase('alice.martin@gmail.com')?->getId());
        $this->assertSame($withCapitals->getId(), $repository->findOneByEmailIgnoringCase('Alice.Martin@gmail.com')?->getId());

        // Saisie identique à aucun des deux : le plus ancien, toujours le même.
        $this->assertSame($withCapitals->getId(), $repository->findOneByEmailIgnoringCase('ALICE.MARTIN@GMAIL.COM')?->getId());

        // Espaces autour de la saisie ignorés ; adresse inconnue ou vide : aucun compte.
        $this->assertSame($lowercase->getId(), $repository->findOneByEmailIgnoringCase('  alice.martin@gmail.com  ')?->getId());
        $this->assertNull($repository->findOneByEmailIgnoringCase('bob.martin@gmail.com'));
        $this->assertNull($repository->findOneByEmailIgnoringCase('   '));
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    /** Inscription par le formulaire /register (prénom, nom et mot de passe valides). */
    private function register(string $email): void
    {
        $this->client->request('GET', '/register');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/register', [
            'first_name'       => 'Alice',
            'last_name'        => 'Martin',
            'email'            => $email,
            'password'         => self::PASSWORD,
            'confirm_password' => self::PASSWORD,
            '_csrf_token'      => $csrfToken,
        ]);
    }

    /** Demande de réinitialisation par le formulaire « Mot de passe oublié ». */
    private function requestPasswordReset(string $typedEmail): void
    {
        $this->client->request('GET', '/mot-de-passe-oublie');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/mot-de-passe-oublie', [
            'email'       => $typedEmail,
            '_csrf_token' => $csrfToken,
        ]);
    }

    /** Connexion par le formulaire /login (form_login de security.yaml). */
    private function login(string $email, string $password): void
    {
        $this->client->request('GET', '/login');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/login', [
            'email'       => $email,
            'password'    => $password,
            '_csrf_token' => $csrfToken,
        ]);
    }

    /**
     * Chemin de la redirection qui suit un POST /login.
     * Connexion refusée → « /login » (failure_path) ; acceptée → une autre page.
     */
    private function redirectPath(): string
    {
        $this->assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');

        return (string) parse_url($location, PHP_URL_PATH);
    }

    private function userRepository(): UserRepository
    {
        /** @var UserRepository $repository */
        $repository = static::getContainer()->get(UserRepository::class);

        return $repository;
    }

    /** Limiteur du renvoi du lien de confirmation (verify_email_limiter, framework.yaml). */
    private function resendLimiter(): RateLimiterFactoryInterface
    {
        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.verify_email_limiter');

        return $factory;
    }

    /**
     * Le vrai GoogleAuthenticator, branché sur un faux client Google qui répond
     * comme Google après le clic sur « Se connecter avec Google » : un jeton
     * d'accès, puis le profil avec l'adresse $googleEmail.
     */
    private function googleAuthenticatorReturning(string $googleEmail): GoogleAuthenticator
    {
        $googleClient = $this->createStub(OAuth2ClientInterface::class);
        $googleClient->method('getAccessToken')->willReturn(new AccessToken(['access_token' => 'jeton-factice']));
        $googleClient->method('fetchUserFromToken')->willReturn(new GoogleUser([
            'sub'   => '123456789',
            'email' => $googleEmail,
        ]));

        $clientRegistry = $this->createStub(ClientRegistry::class);
        $clientRegistry->method('getClient')->willReturn($googleClient);

        $container = static::getContainer();

        /** @var RouterInterface $router */
        $router = $container->get(RouterInterface::class);
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = $container->get(UserPasswordHasherInterface::class);
        /** @var AuthorizationCheckerInterface $authChecker */
        $authChecker = $container->get(AuthorizationCheckerInterface::class);
        /** @var MatchingFormSessionService $matchingFormSession */
        $matchingFormSession = $container->get(MatchingFormSessionService::class);

        return new GoogleAuthenticator(
            $clientRegistry,
            $router,
            $this->userRepository(),
            $this->em,
            $hasher,
            $authChecker,
            $matchingFormSession,
        );
    }
}
