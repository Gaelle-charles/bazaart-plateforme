<?php

declare(strict_types=1);

namespace App\Service;

/**
 * AnthropicApi — Réglages communs et lecture des réponses de l'API Anthropic (Claude).
 *
 * ── POURQUOI CETTE CLASSE ? ──────────────────────────────────────────────────
 * Claude sert de SECOURS quand Mistral (le fournisseur par défaut) échoue ou n'est
 * pas choisi. Deux services l'appellent : LlmExtractorService (extraction des
 * opportunités, découverte de sources, test de clé) et ListingUrlDiscoverer
 * (recherche de la page-liste d'un site). Avant décembre 2026, chacun écrivait
 * en dur le nom du modèle, l'URL et la version de l'API. Résultat : pour changer
 * de modèle, il fallait penser à modifier plusieurs fichiers.
 * Désormais, tout ce qui est commun aux appels Claude vit ICI : on change le
 * modèle à un seul endroit.
 *
 * ── POURQUOI DES MÉTHODES STATIQUES ? ────────────────────────────────────────
 * La classe n'a aucun état et aucune dépendance (pas de client HTTP, pas de BDD) :
 * elle ne fait que construire des tableaux et en lire. Des méthodes statiques
 * suffisent, et elles se testent sans rien simuler (cf. AnthropicApiTest).
 * Le constructeur privé empêche de l'instancier par erreur : ce n'est pas un
 * service Symfony à injecter, c'est une "boîte à outils".
 *
 * ── LE MODÈLE : CLAUDE HAIKU 5.5 ─────────────────────────────────────────────
 * Passé de Claude Haiku 4.5 à Claude Haiku 5.5 le 28/12/2026. Tarifs Anthropic
 * par million de tokens lus / écrits :
 *   - Haiku 4.5 : 1 $ / 5 $
 *   - Haiku 5.5 : 0,10 $ / 0,50 $ tant que le prompt fait moins de 100 000 tokens
 *     (0,50 $ / 2,50 $ au-delà ; nos prompts restent à quelques milliers de tokens).
 * Haiku 5.5 découpe le même texte en environ 30 % de tokens EN PLUS : le gain réel
 * par appel est donc d'environ 7 à 8 fois, pas 10.
 *
 * ── TROIS DIFFÉRENCES DE HAIKU 5.5 QUI ONT IMPOSÉ DES CHANGEMENTS ────────────
 *   1. Il RÉFLÉCHIT par défaut : la réponse peut commencer par un bloc "thinking"
 *      avant le bloc "text". Lire `content[0]['text']` ne marche plus → on passe
 *      par extractText(), qui lit les blocs selon leur TYPE.
 *   2. La réflexion consomme des tokens sur max_tokens. Nos plafonds sont fixes
 *      (5 pour le test de clé, 200 pour la page-liste) → on la DÉSACTIVE dans
 *      buildPayload(). Haiku 4.5 ne réfléchissait pas non plus : le comportement
 *      reste donc le même qu'avant.
 *   3. Il peut REFUSER une demande (stop_reason = "refusal", réponse HTTP 200) →
 *      isRefusal() et refusalCategory() permettent de le journaliser proprement.
 * Rappel : Haiku 5.5 renvoie une erreur 400 si on envoie temperature, top_p ou
 * top_k avec une valeur autre que celle par défaut. Aucun de nos appels n'en
 * envoie : NE PAS en ajouter dans buildPayload().
 */
final class AnthropicApi
{
    /**
     * Point d'entrée de l'API Messages d'Anthropic (le seul que l'on utilise).
     */
    public const API_URL = 'https://api.anthropic.com/v1/messages';

    /**
     * Version de l'API envoyée dans le header "anthropic-version" (obligatoire).
     * On garde 2023-06-01 : c'est la version avec laquelle tout le code a été écrit.
     */
    public const API_VERSION = '2023-06-01';

    /**
     * Modèle Claude utilisé par tous les appels de secours.
     * L'identifiant s'écrit tel quel, sans date à la fin.
     */
    public const MODEL = 'claude-haiku-5-5';

    /**
     * Niveau d'effort envoyé dans output_config.
     *
     * Pourquoi l'écrire alors que "medium" est déjà la valeur par défaut de Haiku 5.5 ?
     *   → La réflexion ne peut être désactivée qu'à un effort "high" ou en dessous
     *     ("xhigh" et "max" renvoient une erreur 400 avec thinking = disabled).
     *     En l'écrivant, on ne dépend pas d'un futur changement de la valeur par défaut.
     */
    public const EFFORT = 'medium';

    /**
     * Classe utilitaire : pas d'instance (voir le docblock de la classe).
     */
    private function __construct()
    {
    }

    /**
     * Headers HTTP communs à tous les appels Claude.
     *
     * @param string $apiKey Clé API Anthropic (lue en BDD, table app_settings)
     * @return array<string, string>
     */
    public static function headers(string $apiKey): array
    {
        return [
            // Authentification par clé API
            'x-api-key'         => $apiKey,
            // Version de l'API (obligatoire chez Anthropic)
            'anthropic-version' => self::API_VERSION,
            'content-type'      => 'application/json',
        ];
    }

    /**
     * Construit le corps JSON d'une requête vers Claude.
     *
     * Tous les appels passent par ici, pour que le modèle, la réflexion désactivée
     * et l'effort soient TOUJOURS les mêmes.
     *
     * @param int                                          $maxTokens Plafond de tokens de la réponse
     * @param array<int, array{role: string, content: string}> $messages  Messages (le dernier doit venir de 'user' :
     *                                                                Haiku 5.5 refuse qu'on pré-remplisse la réponse)
     * @param string|null                                  $system    Prompt système (null = pas de prompt système)
     * @return array<string, mixed>
     */
    public static function buildPayload(int $maxTokens, array $messages, ?string $system = null): array
    {
        $payload = [
            'model'         => self::MODEL,
            'max_tokens'    => $maxTokens,
            // Réflexion désactivée : nos plafonds de tokens sont dimensionnés pour la
            // réponse seule, et l'extraction JSON n'a pas besoin de raisonnement.
            // Sans cette ligne, Haiku 5.5 réfléchirait (adaptive) et pourrait épuiser
            // max_tokens avant d'écrire le moindre caractère de réponse.
            'thinking'      => ['type' => 'disabled'],
            // Effort explicite (voir la constante EFFORT pour le pourquoi).
            'output_config' => ['effort' => self::EFFORT],
            'messages'      => $messages,
        ];

        // Le prompt système est facultatif (le test de clé n'en a pas)
        if ($system !== null) {
            $payload['system'] = $system;
        }

        return $payload;
    }

    /**
     * Renvoie le texte de la réponse de Claude, en lisant les blocs selon leur TYPE.
     *
     * Une réponse Anthropic ressemble à :
     *   { "content": [ { "type": "thinking", ... }, { "type": "text", "text": "..." } ], ... }
     *
     * On ne prend que les blocs "text" et on ignore les autres ("thinking" notamment).
     * S'il y a plusieurs blocs "text" (rare, mais l'API a le droit de découper sa
     * réponse), on les recolle dans l'ordre, sans séparateur : ce sont les morceaux
     * d'un même texte.
     *
     * Ne lève jamais d'exception : une réponse mal formée donne une chaîne vide,
     * que les appelants traitent déjà comme "réponse vide".
     *
     * @param array<mixed> $responseData Réponse JSON décodée ($response->toArray())
     */
    public static function extractText(array $responseData): string
    {
        $content = $responseData['content'] ?? null;
        if (!is_array($content)) {
            return '';
        }

        $text = '';
        foreach ($content as $block) {
            // On vérifie la forme de chaque bloc : c'est une donnée externe
            if (!is_array($block) || ($block['type'] ?? null) !== 'text') {
                continue;
            }
            if (is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        return $text;
    }

    /**
     * Indique si Claude a refusé de traiter la demande.
     *
     * Un refus n'est PAS une erreur HTTP : l'API répond 200 avec
     * stop_reason = "refusal". Il faut donc le vérifier AVANT de lire le texte.
     * Haiku 5.5 n'a pas de modèle de repli côté serveur : en cas de refus, on
     * journalise et on renvoie un résultat vide, comme pour les autres échecs.
     *
     * @param array<mixed> $responseData Réponse JSON décodée
     */
    public static function isRefusal(array $responseData): bool
    {
        return ($responseData['stop_reason'] ?? null) === 'refusal';
    }

    /**
     * Catégorie du refus, pour les logs ("cyber", "bio", "frontier_llm",
     * "general_harms"…), ou null si l'API n'en donne pas.
     *
     * @param array<mixed> $responseData Réponse JSON décodée
     */
    public static function refusalCategory(array $responseData): ?string
    {
        $details = $responseData['stop_details'] ?? null;
        if (!is_array($details)) {
            return null;
        }

        $category = $details['category'] ?? null;

        return is_string($category) ? $category : null;
    }
}
