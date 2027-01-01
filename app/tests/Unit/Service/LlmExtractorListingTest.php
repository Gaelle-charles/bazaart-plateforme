<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\DTO\ScrapedOpportunity;
use App\Service\LlmExtractorService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Extraction d'une page de LISTE d'opportunités : les deux pannes réparées.
 *
 * 1. Réponse de l'IA coupée (limite de longueur) : on perdait toutes les
 *    opportunités de la page ; on garde désormais celles écrites en entier.
 * 2. Une seule adresse pour toute la page : chaque opportunité recevait l'adresse
 *    de la page de liste et la déduplication n'en gardait qu'une ; chacune reçoit
 *    désormais sa propre adresse (ou une ancre unique).
 *
 * Ces méthodes sont privées : on les appelle par réflexion, sans construire le
 * service (il exigerait un client HTTP, les réglages et la base).
 */
final class LlmExtractorListingTest extends TestCase
{
    private LlmExtractorService $service;
    /** @var \ReflectionClass<LlmExtractorService> */
    private \ReflectionClass $reflection;

    protected function setUp(): void
    {
        $this->reflection = new \ReflectionClass(LlmExtractorService::class);
        $this->service    = $this->reflection->newInstanceWithoutConstructor();

        // mapItemsToOpportunities() écrit dans le logger : on lui en fournit un muet.
        $logger = $this->reflection->getProperty('logger');
        $logger->setValue($this->service, new NullLogger());
    }

    private function call(string $method, mixed ...$args): mixed
    {
        return $this->reflection->getMethod($method)->invoke($this->service, ...$args);
    }

    public function testSalvageKeepsCompleteItemsOfTruncatedJson(): void
    {
        // Le 3e objet est coupé en plein milieu ; les accolades et guillemets
        // à l'intérieur des chaînes ne doivent pas tromper le découpage.
        $raw = '{"opportunites": [{"titre":"A {x} \"q\"","url":"u1"},{"titre":"B","d":{"k":[1,2]}},{"titre":"C","desc":"coup';

        $items = $this->call('salvageTruncatedItems', $raw);

        self::assertSame(['A {x} "q"', 'B'], array_column($items, 'titre'));
    }

    public function testSalvageReturnsNothingWithoutArray(): void
    {
        self::assertSame([], $this->call('salvageTruncatedItems', 'pas de json'));
    }

    public function testLinksKeepTheirTextAndAreDeduplicated(): void
    {
        $html = '<main><a href="/appels/residence-2027">Résidence   de création 2027</a>'
            . '<a href="mailto:x@y.z">mail</a>'
            . '<a href="/appels/residence-2027">doublon</a></main>';

        $links = $this->call('extractPageLinksWithText', $html, 'https://ex.org/appels');

        self::assertSame(
            [['text' => 'Résidence de création 2027', 'url' => 'https://ex.org/appels/residence-2027']],
            $links,
        );
        self::assertSame(
            '- Résidence de création 2027 → https://ex.org/appels/residence-2027',
            $this->call('formatLinksForPrompt', $links),
        );
    }

    public function testEachOpportunityGetsItsOwnUrl(): void
    {
        $known = $this->reflection->getProperty('knownLinks');
        $known->setValue($this->service, ['https://ex.org/appels/residence-2027']);

        /** @var ScrapedOpportunity[] $opportunities */
        $opportunities = $this->call('mapItemsToOpportunities', [
            // Adresse présente sur la page (à la barre finale près) : acceptée.
            ['titre' => 'Résidence 2027', 'url' => 'https://ex.org/appels/residence-2027/', 'description' => 'd'],
            // Adresse inventée par l'IA : refusée, remplacée par la liste + ancre.
            ['titre' => 'Bourse Été', 'url' => 'https://ex.org/invente', 'description' => 'd'],
            // Pas d'adresse : liste + ancre.
            ['titre' => 'Prix du Jury', 'url' => '', 'description' => 'd'],
        ], 'https://ex.org/appels', 'ex.org');

        $urls = array_map(static fn (ScrapedOpportunity $o): string => $o->url, $opportunities);

        self::assertSame([
            'https://ex.org/appels/residence-2027/',
            'https://ex.org/appels#bourse-ete',
            'https://ex.org/appels#prix-du-jury',
        ], $urls);
        // Le cœur du correctif : aucune adresse en double, donc aucune opportunité
        // écartée par la déduplication par adresse.
        self::assertCount(3, array_unique($urls));
    }
}
