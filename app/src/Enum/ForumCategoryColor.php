<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Couleurs du kit qu'un·e admin peut donner à une catégorie du forum.
 *
 * La valeur de chaque cas est le code hexadécimal de la couleur : c'est ce qui
 * est stocké dans forum_categories.color (colonne VARCHAR(7) déjà existante,
 * donc AUCUNE migration). On limite le choix aux couleurs du kit pour que le
 * forum reste dans la charte : pas de sélecteur de couleur libre.
 *
 * Sans couleur choisie (color = NULL), ForumCategory::getKitSpace() attribue
 * une couleur automatique selon la position de la catégorie.
 */
enum ForumCategoryColor: string
{
    case BleuCaraibe = '#6E96D0';
    case Sauge       = '#9FBB6E';
    case Moutarde    = '#F5C545';
    case Piment      = '#E8401F';
    case VertBwa     = '#264F35';
    case Prune       = '#49092B';
    case Brun        = '#5A3A22';

    /** Nom affiché dans le sélecteur de l'admin. */
    public function label(): string
    {
        return match ($this) {
            self::BleuCaraibe => 'Bleu Caraïbe',
            self::Sauge       => 'Sauge',
            self::Moutarde    => 'Moutarde',
            self::Piment      => 'Piment',
            self::VertBwa     => 'Vert Bwa',
            self::Prune       => 'Prune',
            self::Brun        => 'Brun',
        };
    }

    /**
     * « Espace » CSS de bazaart-kit.css qui porte cette couleur ET son encre
     * (ex. Bleu Caraïbe + encre Marine). Les gabarits posent data-space="…".
     */
    public function space(): string
    {
        return match ($this) {
            self::BleuCaraibe => 'evenements',
            self::Sauge       => 'accompagnement',
            self::Moutarde    => 'opportunites',
            self::Piment      => 'media',
            self::VertBwa     => 'formations',
            self::Prune       => 'lives',
            self::Brun        => 'espace',
        };
    }

    /**
     * Couleurs attribuées automatiquement, dans l'ordre, quand l'admin n'a
     * rien choisi. La Lavande n'y figure pas : c'est le fond de l'en-tête du
     * forum, une tuile Lavande ne s'en détacherait pas.
     *
     * @return list<self>
     */
    public static function automatic(): array
    {
        return [self::VertBwa, self::BleuCaraibe, self::Sauge, self::Moutarde, self::Piment];
    }
}
