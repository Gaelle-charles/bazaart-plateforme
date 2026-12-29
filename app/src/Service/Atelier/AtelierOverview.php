<?php

declare(strict_types=1);

namespace App\Service\Atelier;

use App\Entity\OpportunityApplication;
use App\Entity\User;
use App\Enum\ApplicationStage;
use App\Repository\OpportunityApplicationRepository;
use App\Service\Project\ProjectClock;

/**
 * Lectures de « Mon atelier » : ce que les pages AFFICHENT (ADR-0040, lot 1).
 *
 *   - board()      : le Kanban et la liste mobile, regroupés par étape ;
 *   - overview()   : la vue d'ensemble (échéances, candidatures par étape) ;
 *   - checklist()  : la checklist « Bien démarrer » ;
 *   - dashboardTile() : la tuile du tableau de bord artiste.
 *
 * Séparé d'AtelierService (les écritures) pour que chaque classe reste courte et
 * qu'on voie d'un coup d'œil ce qui modifie la base et ce qui ne fait que lire.
 *
 * Les dates limites sont triées en PHP et non en SQL : la date qui compte est la
 * plus proche entre l'échéance personnelle et la date officielle de la fiche
 * (OpportunityApplication::getEffectiveDeadline()), un calcul simple en PHP mais
 * pénible en DQL. Un artiste a au plus quelques dizaines de candidatures ouvertes.
 */
final class AtelierOverview
{
    /** Horizon court de la vue d'ensemble : « cette semaine ». */
    public const SOON_DAYS = 7;

    /** Horizon long de la vue d'ensemble : « ce mois-ci ». */
    public const LATER_DAYS = 30;

    /** Nombre de dates limites affichées sur la tuile du tableau de bord. */
    public const TILE_DEADLINES = 3;

    public function __construct(
        private readonly OpportunityApplicationRepository $applications,
        private readonly ProjectClock $clock,
    ) {}

    /**
     * Aujourd'hui à minuit, dans le fuseau du projet (Guadeloupe par défaut) :
     * la référence des pastilles « J-3 » des pages de l'atelier.
     */
    public function today(): \DateTimeImmutable
    {
        return $this->clock->today();
    }

    /**
     * Heure courante dans le fuseau du site (PROJECT_TIMEZONE), pour l'affichage
     * « Enregistré à 14:32 » des notes. Le serveur tourne en UTC : sans cette
     * conversion, l'artiste verrait une heure décalée.
     */
    public function localNow(): \DateTimeImmutable
    {
        return $this->clock->toLocal($this->clock->now());
    }

    /**
     * Candidatures regroupées par étape, dans l'ordre du Kanban.
     *
     * @param string|null $origin filtre « origine » (voir OpportunityApplicationRepository)
     *
     * @return array{stages: array<string, list<OpportunityApplication>>, total: int}
     *         stages : clé = valeur de ApplicationStage, toutes les étapes présentes
     */
    public function board(User $user, ?string $origin): array
    {
        $stages = [];
        foreach (ApplicationStage::cases() as $stage) {
            $stages[$stage->value] = [];
        }

        $all = $this->applications->findForBoard($user, $origin);
        foreach ($all as $application) {
            $stages[$application->getStage()->value][] = $application;
        }

        return ['stages' => $stages, 'total' => \count($all)];
    }

    /**
     * Données de la vue d'ensemble.
     *
     * @return array{
     *     counts: array<string, int>,
     *     openTotal: int,
     *     closedTotal: int,
     *     soon: list<OpportunityApplication>,
     *     later: list<OpportunityApplication>,
     *     overdue: list<OpportunityApplication>,
     *     today: \DateTimeImmutable
     * }
     *   - soon    : date limite dans les 7 prochains jours (aujourd'hui compris) ;
     *   - later   : date limite entre J+8 et J+30 ;
     *   - overdue : date limite dépassée mais candidature toujours ouverte
     *               (l'artiste a peut-être oublié de la ranger).
     */
    public function overview(User $user): array
    {
        $today  = $this->clock->today();
        $counts = $this->applications->countByStageForUser($user);

        $openTotal = 0;
        foreach (ApplicationStage::openStages() as $stage) {
            $openTotal += $counts[$stage->value];
        }
        $closedTotal = 0;
        foreach (ApplicationStage::closedStages() as $stage) {
            $closedTotal += $counts[$stage->value];
        }

        $soon = $later = $overdue = [];
        foreach ($this->sortByDeadline($this->applications->findOpenForUser($user)) as $application) {
            $days = $application->daysUntilDeadline($today);
            if ($days === null) {
                continue;
            }
            if ($days < 0) {
                $overdue[] = $application;
            } elseif ($days <= self::SOON_DAYS) {
                $soon[] = $application;
            } elseif ($days <= self::LATER_DAYS) {
                $later[] = $application;
            }
        }

        return [
            'counts'      => $counts,
            'openTotal'   => $openTotal,
            'closedTotal' => $closedTotal,
            'soon'        => $soon,
            'later'       => $later,
            'overdue'     => $overdue,
            'today'       => $today,
        ];
    }

    /**
     * Checklist « Bien démarrer » de la vue d'ensemble.
     *
     * Les cases se cochent toutes seules d'après les données : pas de case à
     * cocher à la main, donc pas d'état à stocker (seulement « masquée »). Les
     * lots suivants ajouteront « Créer un premier projet » et « Ajouter un premier
     * document » (ADR-0040 §1).
     *
     * @return list<array{key: string, label: string, hint: string, done: bool, route: string}>
     */
    public function checklist(User $user): array
    {
        return [
            [
                'key'   => 'catalogue',
                'label' => 'Retenir une opportunité du catalogue',
                'hint'  => 'Le cœur d\'une fiche, ou un swipe vers la droite sur l\'accueil.',
                'done'  => $this->applications->userHasApplication($user, false),
                'route' => 'app_resource_index',
            ],
            [
                'key'   => 'external',
                'label' => 'Ajouter une candidature trouvée ailleurs',
                'hint'  => 'Un appel repéré sur un autre site, dans une newsletter, par le bouche-à-oreille.',
                'done'  => $this->applications->userHasApplication($user, true),
                'route' => 'app_atelier_application_new',
            ],
            [
                'key'   => 'progress',
                'label' => 'Faire avancer une candidature',
                'hint'  => 'Change son étape ou écris tes premières notes dans sa fiche.',
                'done'  => $this->applications->userHasWorkedOnApplication($user),
                'route' => 'app_atelier_applications',
            ],
        ];
    }

    /**
     * Faut-il afficher la checklist ? Oui tant qu'elle n'est ni masquée ni terminée.
     *
     * @param list<array{done: bool}> $checklist
     */
    public function isChecklistVisible(User $user, array $checklist): bool
    {
        if ($user->getAtelierChecklistHiddenAt() !== null) {
            return false;
        }

        foreach ($checklist as $item) {
            if (!$item['done']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tuile « Mon atelier » du tableau de bord artiste : nombre de candidatures en
     * cours et les 3 prochaines dates limites (aujourd'hui compris).
     *
     * @return array{openTotal: int, next: list<OpportunityApplication>, today: \DateTimeImmutable}
     */
    public function dashboardTile(User $user): array
    {
        $today = $this->clock->today();
        $open  = $this->applications->findOpenForUser($user);

        $next = array_values(array_filter(
            $this->sortByDeadline($open),
            static fn (OpportunityApplication $a): bool => ($a->daysUntilDeadline($today) ?? -1) >= 0,
        ));

        return [
            'openTotal' => \count($open),
            'next'      => \array_slice($next, 0, self::TILE_DEADLINES),
            'today'     => $today,
        ];
    }

    /**
     * Trie par date limite effective, la plus proche d'abord ; les candidatures
     * sans date passent à la fin.
     *
     * @param list<OpportunityApplication> $applications
     *
     * @return list<OpportunityApplication>
     */
    private function sortByDeadline(array $applications): array
    {
        usort($applications, static function (OpportunityApplication $a, OpportunityApplication $b): int {
            $da = $a->getEffectiveDeadline();
            $db = $b->getEffectiveDeadline();

            if ($da === null || $db === null) {
                // null en dernier ; deux null : ordre indifférent
                return ($da === null) <=> ($db === null);
            }

            return $da <=> $db;
        });

        return $applications;
    }
}
