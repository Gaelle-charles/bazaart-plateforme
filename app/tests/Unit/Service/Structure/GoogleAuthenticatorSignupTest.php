<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\Entity\OrganizationProfile;
use App\Entity\User;
use App\Enum\SignupProfileType;
use App\Exception\EmailNotVerifiedException;
use App\Repository\UserRepository;
use App\Security\GoogleAuthenticator;
use App\Security\PostLoginRedirectResolver;
use App\Security\Voter\MatchingVoter;
use App\Security\Voter\StructureVoter;
use App\Service\AuthService;
use App\Service\MatchingFormSessionService;
use App\Service\SignupProfileSessionService;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use KnpU\OAuth2ClientBundle\Exception\MissingAuthorizationCodeException;
use League\OAuth2\Client\Provider\GoogleUser;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * GoogleAuthenticator (ADR-0046, D2) : le choix « Artiste » ou « Structure » (valeur
 * technique 'organisation') fait sur le bouton Google de la page d'inscription.
 *
 *   - un NOUVEAU compte reçoit les rôles du choix (AuthService::applySignupProfile()) :
 *     « Structure » → aucun rôle, marqueur de demande ; sans choix → ROLE_ARTIST ;
 *   - un compte EXISTANT garde ses rôles ; si « Structure » était choisi, le signal
 *     « compte existant » est posé pour PostLoginRedirectResolver (étape 0 bis) ;
 *   - le choix est lu et effacé au début d'authenticate() : il ne sert qu'une fois ;
 *   - onAuthenticationFailure() efface le signal « compte existant », et envoie un
 *     compte pas encore confirmé vers « Mot de passe oublié » ;
 *   - onAuthenticationSuccess() délègue au résolveur (même ordre que le formulaire).
 *
 * Doubles : ClientRegistry et OAuth2ClientInterface simulés ; AccessToken et GoogleUser
 * réels ; vrai AuthService construit avec des simulacres ; vrai SignupProfileSessionService ;
 * vrai PostLoginRedirectResolver (classe finale) avec un routeur qui renvoie « / » suivi
 * du nom de route ; vraie Session sur MockArraySessionStorage.
 */
class GoogleAuthenticatorSignupTest extends TestCase
{
    private const string GOOGLE_EMAIL = 'collectif.kreyol@gmail.com';

    private Session $session;
    private Request $request;
    private SignupProfileSessionService $signupProfileSession;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->request = Request::create('http://localhost/connect/google/callback');
        $this->request->setSession($this->session);

        $this->signupProfileSession = new SignupProfileSessionService();
    }

    // ─── Nouveau compte ─────────────────────────────────────────────────────

    public function testNouveauCompteOrganisation(): void
    {
        // Bouton Google de la page d'inscription avec « Structure » choisi
        // (GoogleController::connect() a appelé remember()).
        $this->signupProfileSession->remember($this->session, SignupProfileType::Organisation);
        self::assertSame('organisation', $this->session->get(SignupProfileSessionService::SESSION_KEY));

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->with(self::isInstanceOf(User::class));
        $em->expects(self::once())->method('flush');

        $passport = $this->authenticator(existingUser: null, em: $em)->authenticate($this->request);

        // Le choix est consommé dès authenticate(), avant même le chargement du compte.
        self::assertFalse($this->session->has(SignupProfileSessionService::SESSION_KEY));

        $user = $passport->getUser();
        self::assertInstanceOf(User::class, $user);
        self::assertSame(self::GOOGLE_EMAIL, $user->getEmail());
        // Aucun rôle stocké : ni ROLE_ARTIST ni ROLE_STRUCTURE avant la validation.
        self::assertSame([], $user->getStoredRoles());
        self::assertSame(['ROLE_USER'], $user->getRoles());
        // Marqueur de demande posé : état « demande à envoyer ».
        self::assertNotNull($user->getStructureRequestedAt());
        self::assertSame('to_send', $user->getStructureRequestStatus());
        // Adresse déjà vérifiée par Google.
        self::assertTrue($user->isVerified());
        self::assertSame('mot-de-passe-hache', $user->getPassword());
        // Un compte NOUVEAU n'est pas un « compte existant » : pas de signal.
        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
    }

    public function testNouveauCompteSansChoixEstArtiste(): void
    {
        // Bouton Google de la page de connexion : aucun choix en session.
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->with(self::isInstanceOf(User::class));
        $em->expects(self::once())->method('flush');

        $user = $this->authenticator(existingUser: null, em: $em)->authenticate($this->request)->getUser();

        self::assertInstanceOf(User::class, $user);
        // Comportement d'avant ADR-0046 (ADR-0029, Option A).
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        self::assertNull($user->getStructureRequestedAt());
        self::assertNull($user->getStructureRequestStatus());
        self::assertTrue($user->isVerified());
        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
    }

    public function testValeurInconnueEnSessionDonneUnCompteArtiste(): void
    {
        // Valeur ancienne ou trafiquée : liste blanche, donc « Artiste », et effacée.
        $this->session->set(SignupProfileSessionService::SESSION_KEY, 'admin');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist');
        $em->expects(self::once())->method('flush');

        $user = $this->authenticator(existingUser: null, em: $em)->authenticate($this->request)->getUser();

        self::assertInstanceOf(User::class, $user);
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        self::assertFalse($this->session->has(SignupProfileSessionService::SESSION_KEY));
    }

    // ─── Compte existant ────────────────────────────────────────────────────

    #[DataProvider('existingAccountProvider')]
    public function testCompteExistantGardeSesRoles(\Closure $makeUser): void
    {
        /** @var User $existing */
        $existing      = $makeUser();
        $rolesBefore   = $existing->getStoredRoles();
        $markerBefore  = $existing->getStructureRequestedAt();
        $statusBefore  = $existing->getStructureRequestStatus();

        $this->signupProfileSession->remember($this->session, SignupProfileType::Organisation);

        // Rien n'est créé ni enregistré pour un compte qui existe déjà.
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');

        $user = $this->authenticator(existingUser: $existing, em: $em)->authenticate($this->request)->getUser();

        self::assertSame($existing, $user);
        self::assertSame($rolesBefore, $existing->getStoredRoles());
        self::assertSame($markerBefore, $existing->getStructureRequestedAt());
        self::assertSame($statusBefore, $existing->getStructureRequestStatus());
        // Le choix est consommé : il ne resservira pas à la connexion suivante.
        self::assertFalse($this->session->has(SignupProfileSessionService::SESSION_KEY));
    }

    /**
     * @return iterable<string, array{\Closure(): User}>
     */
    public static function existingAccountProvider(): iterable
    {
        yield 'artiste' => [static fn (): User => self::existingUser(['ROLE_ARTIST', 'ROLE_MODERATOR'])];
        yield 'admin'   => [static fn (): User => self::existingUser(['ROLE_ADMIN'])];
        yield 'structure validée' => [static function (): User {
            $user    = self::existingUser(['ROLE_STRUCTURE']);
            $profile = (new OrganizationProfile())
                ->setUser($user)
                ->setName('Collectif Kréyol')
                ->setStructureApplicationAt(new \DateTime('-3 days'))
                ->setIsStructurePartner(true);
            $user->setOrganizationProfile($profile);

            return $user;
        }];
        yield 'demande à envoyer' => [static fn (): User => self::existingUser([])->setStructureRequestedAt(new \DateTimeImmutable('-1 day'))];
        yield 'membre sans rôle'  => [static fn (): User => self::existingUser([])];
    }

    public function testCompteExistantAvecChoixOrganisationEstPrevenu(): void
    {
        $existing = self::existingUser(['ROLE_ARTIST']);

        // Avec le choix « Structure » : rôles inchangés, signal posé pour le résolveur.
        $this->signupProfileSession->remember($this->session, SignupProfileType::Organisation);
        $user = $this->authenticator(existingUser: $existing)->authenticate($this->request)->getUser();

        self::assertSame($existing, $user);
        self::assertSame(['ROLE_ARTIST'], $existing->getStoredRoles());
        self::assertTrue($this->session->get(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));

        // Sans choix (bouton de la page de connexion) : aucun signal.
        $this->session->clear();
        $this->authenticator(existingUser: $existing)->authenticate($this->request)->getUser();

        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
    }

    // ─── Échec et succès ────────────────────────────────────────────────────

    public function testChoixConsommeMemeSiGoogleEchoue(): void
    {
        // Le choix est lu AVANT l'échange avec Google : si cet échange échoue, il est
        // perdu (un nouveau clic le renvoie, puisque le bouton porte ?profil=).
        $this->signupProfileSession->remember($this->session, SignupProfileType::Organisation);

        $client = $this->createStub(OAuth2ClientInterface::class);
        $client->method('getAccessToken')->willThrowException(new MissingAuthorizationCodeException());

        try {
            $this->authenticator(existingUser: null, client: $client)->authenticate($this->request);
            self::fail('Sans code d\'autorisation, authenticate() doit lever une AuthenticationException.');
        } catch (AuthenticationException) {
            // Attendu : NoAuthCodeAuthenticationException.
        }

        self::assertFalse($this->session->has(SignupProfileSessionService::SESSION_KEY));
    }

    public function testEchecDeConnexionEffaceLeSignalCompteExistant(): void
    {
        // Signal posé par authenticate(), puis compte refusé (anonymisé ou non
        // confirmé, refusé par UserChecker) : il ne doit pas ressortir plus tard.
        $this->signupProfileSession->markExistingAccount($this->session);

        $response = $this->authenticator(existingUser: null)->onAuthenticationFailure($this->request, new AuthenticationException());

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app_login', $response->getTargetUrl());
        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
        // Message général, neutre (avant : « Veuillez réessayer », qui vouvoyait).
        self::assertSame(
            ['error' => ['La connexion via Google a échoué. Merci de réessayer.']],
            $this->session->getFlashBag()->peekAll(),
        );
    }

    public function testCompteNonConfirmeMeneAuMotDePasseOublie(): void
    {
        // Compte inscrit par le formulaire, jamais confirmé, retrouvé par Google :
        // UserChecker lève EmailNotVerifiedException (relecture du 28/12/2026).
        // Direction « Mot de passe oublié », dont le lien remplace le mot de passe
        // choisi à la création et confirme l'adresse, plutôt que la page de connexion,
        // où réessayer échouait à chaque fois.
        $this->signupProfileSession->markExistingAccount($this->session);

        $response = $this->authenticator(existingUser: null)->onAuthenticationFailure(
            $this->request,
            new EmailNotVerifiedException('Cette adresse email n\'est pas encore confirmée.'),
        );

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app_forgot_password', $response->getTargetUrl());
        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
        self::assertSame(
            ['info' => [
                'Un compte existe déjà avec cette adresse email, mais elle n\'est pas encore confirmée. '
                . 'Pour accéder à ce compte, il suffit de demander ci-dessous un nouveau mot de passe : '
                . 'le lien, envoyé à cette adresse, confirme aussi le compte.',
            ]],
            $this->session->getFlashBag()->peekAll(),
        );
    }

    public function testSuccesDUnNouveauCompteStructureMeneAuFormulaire(): void
    {
        $user = self::existingUser([])->setStructureRequestedAt(new \DateTimeImmutable());

        $response = $this->authenticator(existingUser: null, granted: [StructureVoter::STRUCTURE_PENDING])
            ->onAuthenticationSuccess($this->request, new UsernamePasswordToken($user, 'main', $user->getRoles()), 'main');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app_structure_register', $response->getTargetUrl());
    }

    public function testSuccesSuitDesormaisLaPageDemandee(): void
    {
        // Changement assumé avec ADR-0046 : Google suit la page demandée avant la
        // connexion, comme le formulaire (l'ancienne copie de l'ordre l'ignorait).
        $this->session->set('_security.main.target_path', '/formations');
        $user = self::existingUser(['ROLE_ARTIST']);

        $response = $this->authenticator(existingUser: null, granted: ['ROLE_ARTIST', MatchingVoter::MATCHING_FORM])
            ->onAuthenticationSuccess($this->request, new UsernamePasswordToken($user, 'main', $user->getRoles()), 'main');

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/formations', $response->getTargetUrl());
        self::assertFalse($this->session->has('_security.main.target_path'));
    }

    // ─── Outils ─────────────────────────────────────────────────────────────

    /**
     * Construit l'authentificateur avec ses doubles.
     *
     * @param User|null              $existingUser compte renvoyé par
     *                                             UserRepository::findOneByEmailIgnoringCase()
     *                                             (null : aucun compte avec cette adresse,
     *                                             à la casse près, ADR-0045)
     * @param list<string>           $granted      attributs accordés par l'AuthorizationChecker
     *                                             du résolveur (onAuthenticationSuccess())
     */
    private function authenticator(
        ?User $existingUser,
        ?EntityManagerInterface $em = null,
        ?OAuth2ClientInterface $client = null,
        array $granted = [],
    ): GoogleAuthenticator {
        if ($client === null) {
            // Échange réussi avec Google : vrais AccessToken et GoogleUser.
            $client = $this->createStub(OAuth2ClientInterface::class);
            $client->method('getAccessToken')->willReturn(new AccessToken(['access_token' => 'jeton-google']));
            $client->method('fetchUserFromToken')->willReturn(new GoogleUser(['email' => self::GOOGLE_EMAIL, 'sub' => '1']));
        }

        $clientRegistry = $this->createStub(ClientRegistry::class);
        $clientRegistry->method('getClient')->willReturn($client);

        $userRepository = $this->createStub(UserRepository::class);
        // Recherche insensible aux majuscules depuis ADR-0045, comme partout ailleurs.
        $userRepository->method('findOneByEmailIgnoringCase')->willReturn($existingUser);

        $hasher = $this->createStub(UserPasswordHasherInterface::class);
        $hasher->method('hashPassword')->willReturn('mot-de-passe-hache');

        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $name): string => '/' . $name,
        );

        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => in_array($attribute, $granted, true),
        );

        // Vrai AuthService : c'est lui qui applique la règle des rôles d'un nouveau compte.
        $authService = new AuthService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(UserRepository::class),
            $hasher,
        );

        return new GoogleAuthenticator(
            $clientRegistry,
            $router,
            $userRepository,
            $em ?? $this->createStub(EntityManagerInterface::class),
            $hasher,
            $this->signupProfileSession,
            $authService,
            new PostLoginRedirectResolver($router, $authChecker, new MatchingFormSessionService(), $this->signupProfileSession),
        );
    }

    /**
     * Compte déjà en base (vérifié, comme tout compte qui se connecte).
     *
     * @param list<string> $roles rôles stockés
     */
    private static function existingUser(array $roles): User
    {
        return (new User())
            ->setEmail(self::GOOGLE_EMAIL)
            ->setRoles($roles)
            ->setIsVerified(true);
    }
}
