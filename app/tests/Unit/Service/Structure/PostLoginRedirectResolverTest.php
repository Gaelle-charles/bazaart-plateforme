<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\Entity\OrganizationProfile;
use App\Entity\User;
use App\Security\PostLoginRedirectResolver;
use App\Security\Voter\MatchingVoter;
use App\Security\Voter\StructureVoter;
use App\Service\MatchingFormSessionService;
use App\Service\SignupProfileSessionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * PostLoginRedirectResolver (ADR-0044, §2, colonne « Après connexion ») : la seule
 * source de l'ordre des redirections après connexion (formulaire, Google, lien de
 * confirmation d'email).
 *
 * Chaque priorité est vérifiée, dans l'ordre :
 *   0.     demande de compte structure à envoyer → /structure/register ;
 *   0 bis. signal « compte existant » (bouton Google « Structure ») → message et
 *          /structure/register, seulement pour un compte sans demande, ni structure
 *          validée, ni admin ; le signal est effacé dans tous les cas ;
 *   1.     données de matching : accueil #swipe-section avec MATCHING_FORM, sinon
 *          elles sont effacées et on passe au cas suivant ;
 *   2.     page mémorisée, suivie seulement si elle est sur ce site, et toujours retirée ;
 *   3 à 6. admin, espace projets, structure validée, tableau de bord.
 *
 * Doubles :
 *   - RouterInterface : renvoie « / » suivi du nom de route (« /app_dashboard ») ;
 *   - AuthorizationCheckerInterface : répond oui pour une liste d'attributs accordés,
 *     écrite dans chaque test (les voters ont leurs propres tests) ;
 *   - vrais MatchingFormSessionService et SignupProfileSessionService (sans dépendance) ;
 *   - vraie Session sur MockArraySessionStorage (elle a un FlashBag) ;
 *   - requête Request::create('http://localhost/login') : l'hôte courant est
 *     « http://localhost ».
 */
class PostLoginRedirectResolverTest extends TestCase
{
    /** Clé de session de la page mémorisée par le pare-feu « main » (TargetPathTrait). */
    private const string TARGET_PATH_KEY = '_security.main.target_path';

    private Session $session;
    private Request $request;
    private MatchingFormSessionService $matchingFormSession;
    private SignupProfileSessionService $signupProfileSession;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->request = Request::create('http://localhost/login');
        $this->request->setSession($this->session);

        $this->matchingFormSession  = new MatchingFormSessionService();
        $this->signupProfileSession = new SignupProfileSessionService();
    }

    // ─── 0. Demande de compte structure à envoyer ───────────────────────────

    public function testDemandeAEnvoyerRedirigeVersLeFormulaireStructure(): void
    {
        // Tout ce qui pourrait mener ailleurs est en session : page demandée, données
        // de matching, signal « compte existant ».
        $this->session->set(self::TARGET_PATH_KEY, '/mon-profil');
        $this->matchingFormSession->prefillDisplayName($this->session, 'Collectif Kréyol');
        $this->signupProfileSession->markExistingAccount($this->session);

        $response = $this->resolve($this->awaitingStructure(), [StructureVoter::STRUCTURE_PENDING]);

        self::assertSame('/app_structure_register', $response->getTargetUrl());
        // La page demandée est oubliée : elle ne doit pas resservir plus tard.
        self::assertFalse($this->session->has(self::TARGET_PATH_KEY));
        // Le matching est réservé aux artistes : ses données sont effacées.
        self::assertFalse($this->matchingFormSession->hasSessionData($this->session));
        // Le signal est effacé, sans message (la personne arrive déjà sur le formulaire).
        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
        self::assertSame([], $this->session->getFlashBag()->peekAll());
    }

    public function testMarqueurSansStructurePendingNeForcePasLeFormulaire(): void
    {
        // Compte qui a le marqueur d'inscription mais aussi un rôle artiste (cas
        // anormal) : le voter refuse STRUCTURE_PENDING, la priorité 0 ne s'applique pas.
        $user = $this->awaitingStructure();
        $user->setRoles(['ROLE_ARTIST']);

        $response = $this->resolve($user, ['ROLE_ARTIST', MatchingVoter::MATCHING_FORM]);

        self::assertSame('/app_dashboard', $response->getTargetUrl());
    }

    // ─── 0 bis. Bouton Google « Structure » sur un compte existant ──────────

    public function testCompteExistantSansDemandeEstPrevenuEtEnvoyeVersLeFormulaire(): void
    {
        $this->signupProfileSession->markExistingAccount($this->session);
        $this->session->set(self::TARGET_PATH_KEY, '/mon-profil');
        $this->matchingFormSession->prefillDisplayName($this->session, 'Kemi Adéola');

        $response = $this->resolve($this->artist(), ['ROLE_ARTIST', MatchingVoter::MATCHING_FORM]);

        self::assertSame('/app_structure_register', $response->getTargetUrl());
        self::assertSame(
            ['info' => ['Un compte existe déjà avec cette adresse. Pour en faire un compte structure, envoyez la demande ci-dessous.']],
            $this->session->getFlashBag()->peekAll(),
        );
        self::assertSame(
            'Un compte existe déjà avec cette adresse. Pour en faire un compte structure, envoyez la demande ci-dessous.',
            PostLoginRedirectResolver::EXISTING_ACCOUNT_MESSAGE,
        );
        // Le signal ne sert qu'une fois, et ce qui menait ailleurs est oublié.
        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
        self::assertFalse($this->session->has(self::TARGET_PATH_KEY));
        self::assertFalse($this->matchingFormSession->hasSessionData($this->session));
    }

    public function testSignalSurUnAdminPasseALaPrioriteSuivanteSansMessage(): void
    {
        $this->signupProfileSession->markExistingAccount($this->session);

        // La hiérarchie donne tout à un admin, y compris ROLE_ARTIST et le matching.
        $response = $this->resolve($this->user(['ROLE_ADMIN']), ['ROLE_ADMIN', 'ROLE_ARTIST', 'ROLE_STRUCTURE', MatchingVoter::MATCHING_FORM]);

        self::assertSame('/app_admin_dashboard', $response->getTargetUrl());
        self::assertSame([], $this->session->getFlashBag()->peekAll());
        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
    }

    public function testSignalSurUneStructureValideePasseALaPrioriteSuivanteSansMessage(): void
    {
        $this->signupProfileSession->markExistingAccount($this->session);

        $response = $this->resolve($this->validatedStructure(), ['ROLE_STRUCTURE', StructureVoter::STRUCTURE_ONLY]);

        self::assertSame('/app_structure_dashboard', $response->getTargetUrl());
        self::assertSame([], $this->session->getFlashBag()->peekAll());
        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
    }

    public function testSignalSurUnCompteQuiADejaUneDemandePasseALaPrioriteSuivanteSansMessage(): void
    {
        $this->signupProfileSession->markExistingAccount($this->session);

        // Artiste dont la demande est en cours d'examen (état C) : la demande existe
        // déjà, le formulaire n'a rien à lui proposer.
        $candidate = $this->artist();
        $this->attachApplication($candidate, rejected: false);

        $response = $this->resolve($candidate, ['ROLE_ARTIST', MatchingVoter::MATCHING_FORM]);

        self::assertSame('/app_dashboard', $response->getTargetUrl());
        self::assertSame([], $this->session->getFlashBag()->peekAll());
        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
    }

    public function testSansSignalAucunMessage(): void
    {
        $response = $this->resolve($this->artist(), ['ROLE_ARTIST', MatchingVoter::MATCHING_FORM]);

        self::assertSame('/app_dashboard', $response->getTargetUrl());
        self::assertSame([], $this->session->getFlashBag()->peekAll());
    }

    // ─── 1. Données du formulaire de matching ───────────────────────────────

    public function testDonneesDeMatchingAvecDroitAuMatchingRenvoientALAccueil(): void
    {
        $this->matchingFormSession->prefillDisplayName($this->session, 'Kemi Adéola');
        // Une page demandée plus ancienne ne doit pas détourner la personne du matching.
        $this->session->set(self::TARGET_PATH_KEY, '/forum');

        $response = $this->resolve($this->artist(), ['ROLE_ARTIST', MatchingVoter::MATCHING_FORM]);

        self::assertSame('/app_home#swipe-section', $response->getTargetUrl());
        self::assertFalse($this->session->has(self::TARGET_PATH_KEY));
        // Les données restent : l'accueil s'en sert pour préremplir le formulaire.
        self::assertTrue($this->matchingFormSession->hasSessionData($this->session));
    }

    public function testDonneesDeMatchingSansDroitAuMatchingSontEffaceesPuisPrioriteSuivante(): void
    {
        $this->matchingFormSession->prefillDisplayName($this->session, 'Kemi Adéola');

        // Structure validée : pas de MATCHING_FORM.
        $response = $this->resolve($this->validatedStructure(), ['ROLE_STRUCTURE', StructureVoter::STRUCTURE_ONLY]);

        self::assertSame('/app_structure_dashboard', $response->getTargetUrl());
        self::assertFalse($this->matchingFormSession->hasSessionData($this->session));
    }

    public function testDonneesDeMatchingSansDroitLaissentLaPageDemandeeServir(): void
    {
        $this->matchingFormSession->prefillDisplayName($this->session, 'Kemi Adéola');
        $this->session->set(self::TARGET_PATH_KEY, '/structure/dashboard?onglet=offres');

        $response = $this->resolve($this->validatedStructure(), ['ROLE_STRUCTURE', StructureVoter::STRUCTURE_ONLY]);

        // Priorité 2 : la page demandée, puisque le matching ne s'applique pas.
        self::assertSame('/structure/dashboard?onglet=offres', $response->getTargetUrl());
        self::assertFalse($this->matchingFormSession->hasSessionData($this->session));
        self::assertFalse($this->session->has(self::TARGET_PATH_KEY));
    }

    // ─── 2. Page demandée avant la connexion ────────────────────────────────

    #[DataProvider('safeTargetPathProvider')]
    public function testPageMemoriseeSurCeSiteEstSuivie(string $targetPath): void
    {
        $this->session->set(self::TARGET_PATH_KEY, $targetPath);

        // Admin : la page demandée passe avant son tableau de bord (priorité 2 avant 3).
        $response = $this->resolve($this->user(['ROLE_ADMIN']), ['ROLE_ADMIN', 'ROLE_ARTIST', 'ROLE_STRUCTURE', MatchingVoter::MATCHING_FORM]);

        self::assertSame($targetPath, $response->getTargetUrl());
        // Elle ne sert qu'une fois.
        self::assertFalse($this->session->has(self::TARGET_PATH_KEY));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function safeTargetPathProvider(): iterable
    {
        // Forme enregistrée par AuthController::login() (?_target_path).
        yield 'chemin relatif'                  => ['/mon-profil'];
        yield 'chemin relatif avec paramètres'  => ['/atelier/candidatures?etape=a-etudier#kanban'];
        // Forme enregistrée par le pare-feu ($request->getUri()) : même schéma et même hôte.
        yield 'URL absolue sur l\'hôte courant' => ['http://localhost/mon-profil'];
        yield 'URL absolue, racine du site'     => ['http://localhost/'];
    }

    #[DataProvider('unsafeTargetPathProvider')]
    public function testPageMemoriseeHorsDeCeSiteEstIgnoree(string $targetPath): void
    {
        $this->session->set(self::TARGET_PATH_KEY, $targetPath);

        $response = $this->resolve($this->artist(), ['ROLE_ARTIST', MatchingVoter::MATCHING_FORM]);

        // Page ignorée : on passe à la page d'accueil du compte (artiste → tableau de bord).
        self::assertSame('/app_dashboard', $response->getTargetUrl());
        // Elle est retirée de la session dans tous les cas.
        self::assertFalse($this->session->has(self::TARGET_PATH_KEY));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeTargetPathProvider(): iterable
    {
        // URL sans schéma vers un autre site.
        yield 'deux barres obliques'            => ['//evil.example'];
        // Les navigateurs lisent « \ » comme « / » : « /\ » vaut « // ».
        yield 'barre puis barre inverse'        => ['/\\evil.example'];
        // Les navigateurs retirent tabulations et sauts de ligne (norme WHATWG).
        yield 'tabulation entre les barres'     => ["/\t/evil.example"];
        yield 'saut de ligne entre les barres'  => ["/\n/evil.example"];
        yield 'retour chariot entre les barres' => ["/\r/evil.example"];
        // \z et non $ : un saut de ligne final n'est pas accepté.
        yield 'saut de ligne final'             => ["/mon-profil\n"];
        yield 'espace dans le chemin'           => ['/mon profil'];
        // URL absolue vers un autre site, ou vers un hôte qui commence pareil.
        yield 'autre site'                      => ['https://evil.example/'];
        yield 'hôte qui prolonge l\'hôte'       => ['http://localhost.evil.example/'];
        yield 'hôte courant sans barre finale'  => ['http://localhost'];
        yield 'autre schéma, même hôte'         => ['https://localhost/mon-profil'];
        yield 'URL absolue avec saut de ligne'  => ["http://localhost/mon-profil\n"];
        // Ni chemin relatif ni URL de ce site.
        yield 'schéma javascript'               => ['javascript:alert(1)'];
        yield 'chemin sans barre initiale'      => ['mon-profil'];
    }

    public function testPageMemoriseeVideEstIgnoree(): void
    {
        $this->session->set(self::TARGET_PATH_KEY, '');

        $response = $this->resolve($this->artist(), ['ROLE_ARTIST', MatchingVoter::MATCHING_FORM]);

        self::assertSame('/app_dashboard', $response->getTargetUrl());
    }

    public function testDemandeEnvoyeeSuitLaPageDemandee(): void
    {
        // Tableau d'ADR-0044 (§2) : demande envoyée ou refusée, sans ROLE_ARTIST →
        // page demandée, sinon tableau de bord.
        $this->session->set(self::TARGET_PATH_KEY, '/formations');

        $response = $this->resolve($this->pendingStructure(rejected: false), [StructureVoter::STRUCTURE_PENDING]);

        self::assertSame('/formations', $response->getTargetUrl());
    }

    // ─── 3 à 6. Page d'accueil selon le type de compte ──────────────────────

    public function testAdminArriveSurLeTableauDeBordAdmin(): void
    {
        $response = $this->resolve(
            $this->user(['ROLE_ADMIN']),
            ['ROLE_ADMIN', 'ROLE_ARTIST', 'ROLE_STRUCTURE', 'ROLE_PROJECT', StructureVoter::STRUCTURE_VIEW_DASHBOARD, MatchingVoter::MATCHING_FORM],
        );

        self::assertSame('/app_admin_dashboard', $response->getTargetUrl());
    }

    public function testMembreDeLEspaceProjetsArriveSurSesProjets(): void
    {
        $response = $this->resolve($this->user(['ROLE_ARTIST', 'ROLE_PROJECT']), ['ROLE_ARTIST', 'ROLE_PROJECT', MatchingVoter::MATCHING_FORM]);

        self::assertSame('/app_admin_pm_overview', $response->getTargetUrl());
    }

    public function testStructureValideeArriveSurSonEspace(): void
    {
        $response = $this->resolve($this->validatedStructure(), ['ROLE_STRUCTURE', StructureVoter::STRUCTURE_ONLY]);

        self::assertSame('/app_structure_dashboard', $response->getTargetUrl());
    }

    public function testArtisteArriveSurLeTableauDeBord(): void
    {
        $response = $this->resolve($this->artist(), ['ROLE_ARTIST', MatchingVoter::MATCHING_FORM]);

        self::assertSame('/app_dashboard', $response->getTargetUrl());
    }

    #[DataProvider('sentApplicationProvider')]
    public function testDemandeEnvoyeeOuRefuseeArriveSurLeTableauDeBord(bool $rejected): void
    {
        // État B après l'envoi : plus de redirection forcée vers le formulaire.
        $response = $this->resolve($this->pendingStructure($rejected), [StructureVoter::STRUCTURE_PENDING]);

        self::assertSame('/app_dashboard', $response->getTargetUrl());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function sentApplicationProvider(): iterable
    {
        yield 'demande en cours d\'examen' => [false];
        yield 'demande refusée'           => [true];
    }

    // ─── Outils ─────────────────────────────────────────────────────────────

    /**
     * Appelle le résolveur pour ce compte, avec un AuthorizationChecker qui accorde
     * exactement les attributs donnés.
     *
     * @param list<string> $grantedAttributes
     */
    private function resolve(User $user, array $grantedAttributes): RedirectResponse
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $name): string => '/' . $name,
        );

        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => in_array($attribute, $grantedAttributes, true),
        );

        $resolver = new PostLoginRedirectResolver($router, $authChecker, $this->matchingFormSession, $this->signupProfileSession);

        return $resolver->resolve($this->request, new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    /**
     * @param list<string> $roles
     */
    private function user(array $roles): User
    {
        return (new User())->setEmail('compte@test.fr')->setRoles($roles);
    }

    private function artist(): User
    {
        return $this->user(['ROLE_ARTIST']);
    }

    /** « Structure » choisi à l'inscription, demande pas encore envoyée (état B, 'to_send'). */
    private function awaitingStructure(): User
    {
        return $this->user([])->setStructureRequestedAt(new \DateTimeImmutable('-1 hour'));
    }

    /** Demande envoyée (ou refusée) sans rôle artiste (état B, 'pending' ou 'rejected'). */
    private function pendingStructure(bool $rejected): User
    {
        $user = $this->awaitingStructure();
        $this->attachApplication($user, $rejected);

        return $user;
    }

    /** Structure validée « Structure seulement » (état D). */
    private function validatedStructure(): User
    {
        $user    = $this->user(['ROLE_STRUCTURE']);
        $profile = $this->attachApplication($user, rejected: false);
        $profile->setIsStructurePartner(true);

        return $user;
    }

    private function attachApplication(User $user, bool $rejected): OrganizationProfile
    {
        // setUser() AVANT setOrganizationProfile() : la propriété typée
        // OrganizationProfile::$user n'a pas de valeur par défaut.
        $profile = (new OrganizationProfile())
            ->setUser($user)
            ->setName('Collectif Kréyol')
            ->setStructureApplicationAt(new \DateTime('-2 days'));
        if ($rejected) {
            $profile->setStructureRejectedAt(new \DateTimeImmutable('-1 day'));
        }
        $user->setOrganizationProfile($profile);

        return $profile;
    }
}
