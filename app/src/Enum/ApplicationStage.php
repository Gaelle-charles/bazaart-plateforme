<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Étape d'une candidature dans « Mon atelier » (ADR-0040 §3).
 *
 * Une candidature avance de gauche à droite :
 *
 *   À étudier → En préparation → Déposée → Acceptée / Refusée
 *
 * et peut être « Abandonnée » à tout moment : on la range sans la supprimer, pour
 * garder les notes et ce qui a déjà été fait (un artiste ressort souvent un dossier
 * l'année suivante).
 *
 * Valeurs backed 'string' : stockées telles quelles dans la colonne VARCHAR
 * opportunity_applications.stage (lisibles directement en base, contrairement à
 * des entiers). Les valeurs sont en anglais comme le reste du code ; seuls les
 * libellés affichés sont en français.
 *
 * Le Kanban affiche quatre colonnes : les trois premières étapes et une colonne
 * « Résultats » qui regroupe les trois étapes de clôture (Acceptée, Refusée,
 * Abandonnée). Voir isClosed() et kanbanColumn().
 */
enum ApplicationStage: string
{
    case ToStudy       = 'to_study';
    case InPreparation = 'in_preparation';
    case Submitted     = 'submitted';
    case Accepted      = 'accepted';
    case Rejected      = 'rejected';
    case Abandoned     = 'abandoned';

    /**
     * Libellé affiché (badges, liste déroulante du mobile, fiche de travail).
     */
    public function label(): string
    {
        return match ($this) {
            self::ToStudy       => 'À étudier',
            self::InPreparation => 'En préparation',
            self::Submitted     => 'Déposée',
            self::Accepted      => 'Acceptée',
            self::Rejected      => 'Refusée',
            self::Abandoned     => 'Abandonnée',
        };
    }

    /**
     * Vrai pour les trois étapes de clôture.
     *
     * Une candidature close ne compte plus dans « en cours » et n'a plus de date
     * limite à surveiller (la vue d'ensemble l'ignore).
     */
    public function isClosed(): bool
    {
        return match ($this) {
            self::Accepted, self::Rejected, self::Abandoned => true,
            default => false,
        };
    }

    /**
     * Colonne du Kanban où la candidature s'affiche.
     *
     * Les étapes de clôture partagent la colonne « results » : quatre colonnes
     * tiennent sur un écran d'ordinateur, six seraient trop étroites.
     */
    public function kanbanColumn(): string
    {
        return $this->isClosed() ? 'results' : $this->value;
    }

    /**
     * Étapes « en cours », dans l'ordre des colonnes du Kanban.
     *
     * @return list<self>
     */
    public static function openStages(): array
    {
        return [self::ToStudy, self::InPreparation, self::Submitted];
    }

    /**
     * Étapes de clôture, dans l'ordre d'affichage de la colonne « Résultats ».
     *
     * @return list<self>
     */
    public static function closedStages(): array
    {
        return [self::Accepted, self::Rejected, self::Abandoned];
    }
}
