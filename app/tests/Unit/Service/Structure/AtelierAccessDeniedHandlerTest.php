<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\Security\AtelierAccessDeniedHandler;
use App\Security\Voter\AtelierVoter;
use App\Security\Voter\StructureVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * AtelierAccessDeniedHandler (ADR-0044, D6, section 4.9) : une structure (validée ou en
 * attente) qui ouvre une page de « Mon atelier » est renvoyée vers son espace avec un
 * message, au lieu de la page 403 brute. Tout autre refus garde la page 403 (null).
 *
 * Doubles : AuthorizationCheckerInterface simulé (liste d'attributs accordés),
 * RouterInterface simulé (« / » suivi du nom de route), vraie Session sur
 * MockArraySessionStorage (elle a un FlashBag).
 */
class AtelierAccessDeniedHandlerTest extends TestCase
{
    private Session $session;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
    }

    // ─── Redirections ───────────────────────────────────────────────────────

    #[DataProvider('atelierPathProvider')]
    public function testStructureValideeRenvoyeeVersSonEspace(string $path): void
    {
        $response = $this->handle($this->request('GET', $path), [StructureVoter::STRUCTURE_ONLY]);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app_structure_dashboard', $response->getTargetUrl());
        self::assertSame(['info' => ['Mon atelier est réservé aux comptes artistes.']], $this->session->getFlashBag()->peekAll());
    }

    #[DataProvider('atelierPathProvider')]
    public function testDemandeDeCompteStructureRenvoyeeVersLeTableauDeBord(string $path): void
    {
        $response = $this->handle($this->request('GET', $path), [StructureVoter::STRUCTURE_PENDING]);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app_dashboard', $response->getTargetUrl());
        self::assertSame(['info' => [AtelierAccessDeniedHandler::MESSAGE]], $this->session->getFlashBag()->peekAll());
    }

    /**
     * Pages de l'atelier qu'on ouvre dans le navigateur (lien, favori, page mémorisée).
     *
     * @return iterable<string, array{string}>
     */
    public static function atelierPathProvider(): iterable
    {
        yield 'vue d\'ensemble'           => ['/atelier'];
        yield 'liste des candidatures'    => ['/atelier/candidatures'];
        yield 'fiche d\'une candidature'  => ['/atelier/candidatures/12'];
    }

    // ─── Page 403 gardée (null) ─────────────────────────────────────────────

    public function testUnFormulaireEnPostGardeSon403(): void
    {
        self::assertNull($this->handle($this->request('POST', '/atelier/candidatures/12/supprimer'), [StructureVoter::STRUCTURE_ONLY]));
        self::assertSame([], $this->session->getFlashBag()->peekAll());
    }

    public function testUnAppelJavascriptGardeSon403(): void
    {
        $request = $this->request('GET', '/atelier/candidatures');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        self::assertNull($this->handle($request, [StructureVoter::STRUCTURE_ONLY]));
        self::assertSame([], $this->session->getFlashBag()->peekAll());
    }

    #[DataProvider('otherPathProvider')]
    public function testUnRefusHorsDeLAtelierGardeSon403(string $path): void
    {
        self::assertNull($this->handle($this->request('GET', $path), [StructureVoter::STRUCTURE_ONLY]));
        self::assertSame([], $this->session->getFlashBag()->peekAll());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherPathProvider(): iterable
    {
        yield 'administration'                    => ['/admin'];
        yield 'espace projets'                    => ['/admin/projets'];
        // Une adresse qui commence par « /atelier » sans être une page de l'atelier.
        yield 'adresse voisine'                   => ['/ateliers-ecriture'];
    }

    public function testUnCompteQuiAAccesALAtelierGardeSon403(): void
    {
        // Le refus ne vient pas de l'atelier lui-même (la candidature d'une autre
        // artiste, par exemple) : la page 403 reste la bonne réponse, même pour un
        // compte qui serait aussi une structure (admin).
        self::assertNull($this->handle(
            $this->request('GET', '/atelier/candidatures/12'),
            [AtelierVoter::ACCESS, StructureVoter::STRUCTURE_VIEW_DASHBOARD],
        ));

        // AtelierVoter::ACCESS décide seul, avant les attributs de structure. Les voters
        // ne l'accordent jamais avec STRUCTURE_ONLY ou STRUCTURE_PENDING aujourd'hui
        // (ROLE_ARTIST d'un côté, son absence de l'autre) ; la garde reste sûre si l'un
        // d'eux change un jour.
        self::assertNull($this->handle(
            $this->request('GET', '/atelier/candidatures/12'),
            [AtelierVoter::ACCESS, StructureVoter::STRUCTURE_ONLY],
        ));
        self::assertNull($this->handle(
            $this->request('GET', '/atelier'),
            [AtelierVoter::ACCESS, StructureVoter::STRUCTURE_PENDING],
        ));
        self::assertSame([], $this->session->getFlashBag()->peekAll());
    }

    public function testUnCompteNiStructureNiEnAttenteGardeSon403(): void
    {
        // Membre sans rôle, ou ROLE_STRUCTURE sans profil partenaire (cas anormal).
        self::assertNull($this->handle($this->request('GET', '/atelier'), []));
        self::assertNull($this->handle($this->request('GET', '/atelier'), ['ROLE_STRUCTURE']));
        self::assertSame([], $this->session->getFlashBag()->peekAll());
    }

    // ─── Outils ─────────────────────────────────────────────────────────────

    private function request(string $method, string $path): Request
    {
        $request = Request::create('http://localhost' . $path, $method);
        $request->setSession($this->session);

        return $request;
    }

    /**
     * @param list<string> $grantedAttributes attributs accordés au compte connecté
     */
    private function handle(Request $request, array $grantedAttributes): ?Response
    {
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => in_array($attribute, $grantedAttributes, true),
        );

        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturnCallback(
            static fn (string $name): string => '/' . $name,
        );

        return (new AtelierAccessDeniedHandler($authChecker, $router))->handle($request, new AccessDeniedException());
    }
}
