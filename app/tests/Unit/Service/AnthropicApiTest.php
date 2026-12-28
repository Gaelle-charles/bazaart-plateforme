<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\AnthropicApi;
use PHPUnit\Framework\TestCase;

/**
 * AnthropicApiTest — Tests unitaires de la boîte à outils AnthropicApi.
 *
 * ── POURQUOI CES TESTS ? ─────────────────────────────────────────────────────
 * Le passage à Claude Haiku 5.5 (décembre 2026) change la forme des réponses :
 * le modèle réfléchit par défaut, et la réponse peut commencer par un bloc
 * "thinking" avant le bloc "text". L'ancien code lisait content[0]['text'] :
 * avec un bloc "thinking" en tête, il aurait lu une réponse vide.
 * Ces tests vérifient que :
 *   - extractText() lit les blocs selon leur TYPE, pas leur position ;
 *   - un refus (stop_reason = "refusal") est bien détecté ;
 *   - buildPayload() envoie toujours le bon modèle, la réflexion désactivée,
 *     un effort compatible, et jamais de temperature / top_p / top_k
 *     (Haiku 5.5 répond 400 si on en envoie).
 *
 * Classe testée : App\Service\AnthropicApi
 * Type de test  : Unitaire pur (aucune dépendance, aucun réseau, aucune BDD)
 */
class AnthropicApiTest extends TestCase
{
    /**
     * Cas principal : un bloc "thinking" PUIS un bloc "text".
     * C'est exactement le cas qui cassait l'ancien code ($data['content'][0]['text']).
     */
    public function testExtractTextIgnoresThinkingBlockBeforeText(): void
    {
        $response = [
            'content' => [
                // Bloc de réflexion : texte vide par défaut chez Haiku 5.5, seulement une signature
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-abc'],
                ['type' => 'text', 'text' => '[{"titre": "Résidence"}]'],
            ],
            'stop_reason' => 'end_turn',
        ];

        self::assertSame('[{"titre": "Résidence"}]', AnthropicApi::extractText($response));
    }

    /**
     * Si l'API découpe sa réponse en plusieurs blocs "text", on les recolle dans l'ordre.
     */
    public function testExtractTextJoinsSeveralTextBlocks(): void
    {
        $response = [
            'content' => [
                ['type' => 'text', 'text' => '{"listing_url": '],
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
                ['type' => 'text', 'text' => '"https://example.org/appels"}'],
            ],
        ];

        self::assertSame(
            '{"listing_url": "https://example.org/appels"}',
            AnthropicApi::extractText($response)
        );
    }

    /**
     * Réponse sans bloc "text" (ou mal formée) : chaîne vide, jamais d'exception.
     * Les appelants traitent déjà la chaîne vide comme "réponse vide".
     */
    public function testExtractTextReturnsEmptyStringWhenNoTextBlock(): void
    {
        self::assertSame('', AnthropicApi::extractText([]));
        self::assertSame('', AnthropicApi::extractText(['content' => 'pas un tableau']));
        self::assertSame('', AnthropicApi::extractText([
            'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']],
        ]));
    }

    /**
     * Refus : HTTP 200, stop_reason = "refusal", catégorie dans stop_details.
     */
    public function testRefusalIsDetectedWithItsCategory(): void
    {
        $response = [
            'content'      => [],
            'stop_reason'  => 'refusal',
            'stop_details' => ['type' => 'refusal', 'category' => 'cyber', 'explanation' => '...'],
        ];

        self::assertTrue(AnthropicApi::isRefusal($response));
        self::assertSame('cyber', AnthropicApi::refusalCategory($response));
    }

    /**
     * Réponse normale : pas un refus, pas de catégorie.
     * Refus sans catégorie (stop_details absent ou null) : catégorie null, sans erreur.
     */
    public function testNormalResponseIsNotARefusal(): void
    {
        $normal = ['content' => [], 'stop_reason' => 'end_turn', 'stop_details' => null];
        self::assertFalse(AnthropicApi::isRefusal($normal));
        self::assertNull(AnthropicApi::refusalCategory($normal));

        $refusalWithoutCategory = ['stop_reason' => 'refusal'];
        self::assertTrue(AnthropicApi::isRefusal($refusalWithoutCategory));
        self::assertNull(AnthropicApi::refusalCategory($refusalWithoutCategory));
    }

    /**
     * Le corps de requête : bon modèle, réflexion désactivée, effort explicite,
     * prompt système transmis, et aucun paramètre d'échantillonnage.
     */
    public function testBuildPayloadUsesHaiku55WithThinkingDisabled(): void
    {
        $payload = AnthropicApi::buildPayload(
            200,
            [['role' => 'user', 'content' => 'Bonjour']],
            'Tu es un assistant.',
        );

        self::assertSame('claude-haiku-5-5', $payload['model']);
        self::assertSame(200, $payload['max_tokens']);
        self::assertSame(['type' => 'disabled'], $payload['thinking']);
        // La réflexion ne peut être désactivée qu'à un effort "high" ou en dessous
        self::assertContains($payload['output_config']['effort'], ['low', 'medium', 'high']);
        self::assertSame('Tu es un assistant.', $payload['system']);
        self::assertSame([['role' => 'user', 'content' => 'Bonjour']], $payload['messages']);

        // Haiku 5.5 renvoie une erreur 400 sur ces paramètres : ils ne doivent jamais apparaître
        self::assertArrayNotHasKey('temperature', $payload);
        self::assertArrayNotHasKey('top_p', $payload);
        self::assertArrayNotHasKey('top_k', $payload);
    }

    /**
     * Sans prompt système (cas du test de clé), la clé "system" n'est pas envoyée du tout.
     */
    public function testBuildPayloadWithoutSystemPrompt(): void
    {
        $payload = AnthropicApi::buildPayload(5, [['role' => 'user', 'content' => 'ping']]);

        self::assertArrayNotHasKey('system', $payload);
    }

    /**
     * Les headers portent la clé et la version de l'API.
     */
    public function testHeadersCarryKeyAndVersion(): void
    {
        $headers = AnthropicApi::headers('cle-factice');

        self::assertSame('cle-factice', $headers['x-api-key']);
        self::assertSame('2023-06-01', $headers['anthropic-version']);
        self::assertSame('application/json', $headers['content-type']);
    }
}
