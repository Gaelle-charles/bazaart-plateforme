<?php

declare(strict_types=1);

namespace App\DTO\Event;

/**
 * AgendaItem — UNE ligne de l'agenda public (/evenements).
 *
 * Pourquoi un DTO (Data Transfer Object) ?
 *   L'agenda mélange deux sortes de rendez-vous qui vivent dans deux tables
 *   différentes : les formations de type « événement » (entité Course) et les
 *   lives programmés (entité Live). Elles n'ont ni les mêmes champs ni les mêmes
 *   noms de champs (eventStartAt d'un côté, scheduledAt de l'autre).
 *   Plutôt que d'obliger le gabarit Twig à gérer les deux cas partout, le service
 *   EventAgendaService « traduit » chaque rendez-vous dans cette petite forme
 *   commune. Le gabarit n'a plus qu'une boucle toute simple à écrire.
 *
 * Convention Symfony / PHP utilisée :
 *   - « final readonly class » (PHP 8.2) : toutes les propriétés sont en lecture
 *     seule après la construction. Une ligne d'agenda est une valeur calculée,
 *     personne ne doit la modifier après coup.
 *   - « promotion de propriétés » : les paramètres du constructeur déclarés
 *     « public » deviennent directement des propriétés (pas de getters à écrire ;
 *     Twig lit item.title sans rien de plus).
 */
final readonly class AgendaItem
{
    /** Le rendez-vous est une formation de type événement (page /formations/{slug}). */
    public const KIND_EVENT = 'event';

    /** Le rendez-vous est un live programmé (page /lives/{id}, réservée aux membres). */
    public const KIND_LIVE = 'live';

    /**
     * @param string             $kind     KIND_EVENT ou KIND_LIVE : sert à choisir l'étiquette et le lien
     * @param string             $title    Titre saisi dans l'admin (échappé par Twig à l'affichage)
     * @param \DateTimeInterface $startsAt Date et heure de début (sert au tri et à l'heure affichée)
     * @param string             $dayLabel Jour déjà mis en forme en français, ex. « ven. 12 »
     *                                     (le CSS le passe en capitales : « VEN. 12 »)
     * @param string             $monthLabel Mois et année en français, ex. « décembre 2026 » :
     *                                     sert d'intertitre quand l'agenda change de mois
     * @param string             $place    Où ça se passe : la ville, « En visio » ou « En ligne ».
     *                                     ⚠️ Jamais le lien de connexion : il est réservé aux inscrit·es.
     * @param string|null        $slug     Slug de la formation (uniquement pour KIND_EVENT)
     * @param int|null           $liveId   Identifiant du live (uniquement pour KIND_LIVE)
     */
    public function __construct(
        public string $kind,
        public string $title,
        public \DateTimeInterface $startsAt,
        public string $dayLabel,
        public string $monthLabel,
        public string $place,
        public ?string $slug = null,
        public ?int $liveId = null,
    ) {
    }

    /** Raccourci lisible côté Twig : {% if item.live %} (Twig appelle isLive()). */
    public function isLive(): bool
    {
        return self::KIND_LIVE === $this->kind;
    }
}
