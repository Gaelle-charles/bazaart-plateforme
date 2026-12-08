<?php

declare(strict_types=1);

namespace App\Service;

use App\DTO\Event\AgendaItem;
use App\Entity\Course;
use App\Entity\Live;
use App\Enum\CourseEventMode;
use App\Repository\CourseRepository;
use App\Repository\LiveRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * EventAgendaService — construit l'agenda public de la page /evenements.
 *
 * Rôle :
 *   Rassembler, dans UNE seule liste triée par date, tous les rendez-vous à venir :
 *     1. les formations de type « événement » publiées (CourseRepository::findUpcomingEvents) ;
 *     2. les lives programmés (LiveRepository::findUpcoming).
 *
 * Pourquoi un service et pas trois lignes dans le contrôleur ?
 *   Convention du projet : AUCUNE logique métier dans les contrôleurs. Fusionner
 *   deux sources, les trier et choisir quel lieu afficher, c'est de la logique.
 *   Le contrôleur se contente d'appeler getUpcoming() et de passer le résultat
 *   au gabarit. Autre avantage : la page d'accueil pourra réutiliser ce service
 *   pour sa tuile « Événements » sans dupliquer le code.
 *
 * Convention Symfony utilisée : « autowiring ». Symfony lit les types du
 * constructeur et injecte tout seul les deux repositories ; rien à déclarer
 * dans services.yaml.
 */
final class EventAgendaService
{
    /**
     * Nombre maximum de lives repris dans l'agenda. Largement au-dessus du
     * rythme réel (quelques lives par mois) : c'est un garde-fou, pas une limite
     * éditoriale.
     */
    private const MAX_LIVES = 50;

    public function __construct(
        private readonly CourseRepository $courseRepository,
        private readonly LiveRepository $liveRepository,
        // Interrupteur de l'espace Lives (config/services.yaml). #[Autowire] dit à
        // Symfony d'injecter la valeur du paramètre : un bool ne peut pas être
        // deviné par l'autowiring comme l'est un service.
        #[Autowire(param: 'app.lives_enabled')]
        private readonly bool $livesEnabled,
    ) {
    }

    /**
     * Retourne les rendez-vous à venir, du plus proche au plus lointain.
     *
     * @return list<AgendaItem>
     */
    public function getUpcoming(): array
    {
        $items = [];

        foreach ($this->courseRepository->findUpcomingEvents() as $course) {
            $startsAt = $course->getEventStartAt();
            // La requête exclut déjà les événements sans date ; ce test rassure
            // PHPStan (le champ est nullable dans l'entité) et protège la page.
            if (null === $startsAt) {
                continue;
            }

            $items[] = new AgendaItem(
                kind: AgendaItem::KIND_EVENT,
                title: $course->getTitle(),
                startsAt: $startsAt,
                dayLabel: $this->formatDate($startsAt, 'EEE d'),
                monthLabel: $this->formatDate($startsAt, 'MMMM y'),
                place: $this->placeOf($course),
                slug: $course->getSlug(),
            );
        }

        // Lives en pause : ils ne figurent plus dans l'agenda public.
        if ($this->livesEnabled) {
            foreach ($this->liveRepository->findUpcoming(self::MAX_LIVES) as $live) {
                $items[] = $this->fromLive($live);
            }
        }

        // Tri chronologique des deux sources mélangées. L'opérateur « <=> »
        // (spaceship) renvoie -1, 0 ou 1 : exactement ce qu'attend usort().
        usort(
            $items,
            static fn (AgendaItem $a, AgendaItem $b): int => $a->startsAt <=> $b->startsAt,
        );

        return $items;
    }

    /** Traduit un live programmé en ligne d'agenda. */
    private function fromLive(Live $live): AgendaItem
    {
        $startsAt = $live->getScheduledAt();

        return new AgendaItem(
            kind: AgendaItem::KIND_LIVE,
            title: $live->getTitle(),
            startsAt: $startsAt,
            dayLabel: $this->formatDate($startsAt, 'EEE d'),
            monthLabel: $this->formatDate($startsAt, 'MMMM y'),
            // Un live est toujours diffusé en ligne (lien YouTube, Twitch, Zoom…).
            place: 'En ligne',
            liveId: $live->getId(),
        );
    }

    /**
     * Le lieu à afficher pour un événement.
     *
     *   - Présentiel : on n'affiche que la VILLE, c'est-à-dire le dernier morceau
     *     de l'adresse après la dernière virgule (« 12 rue X, 75011 Paris » →
     *     « 75011 Paris »). C'est la même règle que la fiche formation
     *     (course/show.html.twig) : l'adresse complète est donnée aux inscrit·es.
     *   - Visio : « En visio ». Le lien de connexion (eventExternalUrl) n'est
     *     JAMAIS exposé ici : la page est publique.
     */
    private function placeOf(Course $course): string
    {
        if (CourseEventMode::VISIO === $course->getEventMode()) {
            return 'En visio';
        }

        $location = $course->getEventLocation();
        if (null === $location || '' === trim($location)) {
            // Présentiel sans adresse saisie (ou mode non renseigné) : on reste honnête.
            return CourseEventMode::PRESENTIEL === $course->getEventMode() ? 'En présentiel' : 'Lieu à venir';
        }

        $parts = explode(',', $location);

        return trim($parts[array_key_last($parts)]);
    }

    /**
     * Met une date en forme EN FRANÇAIS (« ven. 12 », « décembre 2026 »).
     *
     * Pourquoi IntlDateFormatter et pas date() ? date('D') renvoie toujours
     * l'anglais (« Fri »). L'extension PHP « intl » connaît les noms de jours et
     * de mois de chaque langue. Le motif suit la syntaxe ICU : EEE = jour abrégé,
     * d = jour du mois, MMMM = mois en toutes lettres, y = année.
     *
     * Fuseau : on garde celui de la date telle qu'elle est stockée, comme le fait
     * le filtre Twig |date sur la fiche formation, pour que les deux pages
     * affichent la même chose.
     */
    private function formatDate(\DateTimeInterface $date, string $pattern): string
    {
        $formatter = new \IntlDateFormatter(
            'fr_FR',
            \IntlDateFormatter::NONE,
            \IntlDateFormatter::NONE,
            $date->getTimezone(),
            \IntlDateFormatter::GREGORIAN,
            $pattern,
        );

        $formatted = $formatter->format($date);

        // format() renvoie false en cas d'erreur (rarissime) : on retombe sur un
        // format numérique neutre plutôt que d'afficher une ligne vide.
        return false === $formatted ? $date->format('d/m/Y') : $formatted;
    }
}
