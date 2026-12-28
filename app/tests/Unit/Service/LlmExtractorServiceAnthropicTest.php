<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\DisciplineRepository;
use App\Service\LlmExtractorService;
use App\Service\SettingService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * LlmExtractorServiceAnthropicTest — Extraction d'opportunités via Claude Haiku 5.5,
 * avec une réponse de l'API SIMULÉE (aucun appel réseau réel, aucune clé réelle).
 *
 * ── POURQUOI CE TEST ? ───────────────────────────────────────────────────────
 * Claude Haiku 5.5 peut répondre avec un bloc "thinking" AVANT le bloc "text".
 * On vérifie ici, de bout en bout dans le service, que :
 *   1. l'extraction fonctionne quand la réponse contient "thinking" puis "text" ;
 *   2. la requête envoyée à Anthropic utilise claude-haiku-5-5, la réflexion
 *      désactivée et le plafond de tokens relevé (4 600) ;
 *   3. un refus de Claude (stop_reason = "refusal") donne [] et un warning
 *      journalisé, sans exception.
 *
 * ── COMMENT ON SIMULE L'API ? ────────────────────────────────────────────────
 * MockHttpClient (fourni par symfony/http-client) remplace le vrai client HTTP.
 * On lui donne une fonction qui reçoit la requête (pour qu'on l'inspecte) et
 * renvoie une MockResponse : une fausse réponse HTTP dont on choisit le corps JSON.
 * SettingService et DisciplineRepository sont remplacés par des "stubs" PHPUnit :
 * des objets factices qui renvoient ce qu'on leur dit, sans toucher à la BDD.
 * (Un "mock", lui, vérifie en plus qu'on l'appelle comme prévu : on n'en utilise
 * un que pour le logger du test de refus, où l'on veut contrôler le warning.)
 */
class LlmExtractorServiceAnthropicTest extends TestCase
{
    /**
     * Page HTML minimale contenant une opportunité et un lien "Postuler".
     */
    private const HTML = <<<'HTML'
<html><body><main>
<h1>Résidence de création 2027</h1>
<p>L'Institut Exemple ouvre un appel à candidatures pour une résidence de création à Paris.
Date limite : 15 mars 2027.</p>
<a href="https://example.org/postuler">Postuler</a>
</main></body></html>
HTML;

    /**
     * Cas principal : bloc "thinking" puis bloc "text" → l'opportunité est extraite.
     */
    public function testExtractsOpportunityWhenThinkingBlockComesFirst(): void
    {
        // Ce que "Claude" renvoie : un tableau JSON d'une opportunité, dans le 2e bloc
        $opportunitiesJson = json_encode([[
            'titre'          => 'Résidence de création (Institut Exemple)',
            'type'           => 'Résidence',
            'organisme'      => 'Institut Exemple',
            'country'        => 'France',
            'city'           => 'Paris',
            'disciplines'    => [],
            'deadline'       => '2027-03-15',
            'description'    => 'Résidence de création à Paris pour artistes.',
            'applicationUrl' => 'https://example.org/postuler',
            'url'            => 'https://example.org/residence',
        ]], JSON_THROW_ON_ERROR);

        $apiResponse = [
            'type'        => 'message',
            'role'        => 'assistant',
            'model'       => 'claude-haiku-5-5',
            'content'     => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-factice'],
                ['type' => 'text', 'text' => $opportunitiesJson],
            ],
            'stop_reason' => 'end_turn',
        ];

        // On garde une copie de la requête envoyée pour l'inspecter après coup
        $sentRequest = [];
        $httpClient  = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$sentRequest, $apiResponse): MockResponse {
                $sentRequest = ['method' => $method, 'url' => $url, 'options' => $options];

                return new MockResponse(json_encode($apiResponse, JSON_THROW_ON_ERROR), ['http_code' => 200]);
            }
        );

        $service = $this->createService($httpClient, $this->createStub(LoggerInterface::class));

        $opportunities = $service->extractFromHtml(self::HTML, 'https://example.org/residence', 'exemple.org');

        // ── L'extraction a fonctionné malgré le bloc "thinking" en tête ────────
        self::assertCount(1, $opportunities);
        self::assertSame('Résidence de création (Institut Exemple)', $opportunities[0]->title);
        self::assertSame('Paris', $opportunities[0]->city);

        // ── La requête envoyée est bien celle attendue pour Haiku 5.5 ──────────
        self::assertSame('POST', $sentRequest['method']);
        self::assertSame('https://api.anthropic.com/v1/messages', $sentRequest['url']);

        /** @var array<string, mixed> $body */
        $body = json_decode($sentRequest['options']['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('claude-haiku-5-5', $body['model']);
        self::assertSame(['type' => 'disabled'], $body['thinking']);
        self::assertSame(4600, $body['max_tokens']);
        self::assertArrayNotHasKey('temperature', $body);
    }

    /**
     * Refus de Claude : [] renvoyé, warning journalisé avec la catégorie, pas d'exception.
     */
    public function testRefusalReturnsEmptyListAndLogsWarning(): void
    {
        $apiResponse = [
            'content'      => [],
            'stop_reason'  => 'refusal',
            'stop_details' => ['type' => 'refusal', 'category' => 'general_harms', 'explanation' => '...'],
        ];

        $httpClient = new MockHttpClient(
            new MockResponse(json_encode($apiResponse, JSON_THROW_ON_ERROR), ['http_code' => 200])
        );

        // On exige que le logger reçoive UN warning qui mentionne le refus et sa catégorie
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                self::stringContains('refusé'),
                self::callback(static fn (array $context): bool => ($context['categorie'] ?? null) === 'general_harms')
            );
        // Et aucune erreur : un refus n'est pas une exception
        $logger->expects(self::never())->method('error');

        $service = $this->createService($httpClient, $logger);

        self::assertSame([], $service->extractFromHtml(self::HTML, 'https://example.org/residence', 'exemple.org'));
    }

    /**
     * Construit le service avec des dépendances factices.
     * Le paramètre llm_provider vaut "anthropic" pour forcer le passage par Claude.
     */
    private function createService(MockHttpClient $httpClient, LoggerInterface $logger): LlmExtractorService
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => match ($key) {
                'llm_provider'      => 'anthropic',
                'anthropic_api_key' => 'cle-factice',
                default             => $default,
            }
        );

        // Aucune discipline en base : le prompt contiendra une liste vide, sans importance ici
        $disciplines = $this->createStub(DisciplineRepository::class);
        $disciplines->method('findAllOrdered')->willReturn([]);

        return new LlmExtractorService($httpClient, $settings, $logger, $disciplines);
    }
}
