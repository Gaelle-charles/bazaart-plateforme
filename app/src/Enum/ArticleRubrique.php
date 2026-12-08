<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Rubriques du média BazaArt (« BazaArt média — Vision du site », page 03).
 *
 * POURQUOI UN ENUM ET PAS UNE TABLE ?
 * La liste des rubriques est fixée par la ligne éditoriale : six rubriques
 * + « BazaArt » pour les annonces de l'asso. Chacune a SA couleur du kit, qui
 * est une décision de design, pas une donnée saisie en admin. Un enum garantit
 * qu'un article ne peut pas porter une rubrique inconnue, et regroupe au même
 * endroit le libellé, l'accroche et la couleur.
 *
 * La valeur (ex. 'ta-dose') sert à la fois :
 *   - de valeur stockée en base (colonne articles.rubrique, VARCHAR) ;
 *   - de morceau d'URL (/articles/rubrique/ta-dose) ;
 *   - de suffixe CSS (data-space="rubrique-ta-dose" dans bazaart-kit.css).
 * Ne JAMAIS renommer une valeur sans migration : les articles existants la portent.
 */
enum ArticleRubrique: string
{
    case TaDose    = 'ta-dose';
    case Portraits = 'portraits';
    case Agenda    = 'agenda';
    case Parole    = 'parole';
    case EcranSon  = 'ecran-son';
    case Collabs   = 'collabs';
    case Bazaart   = 'bazaart';

    /** Libellé affiché dans les pilules, les étiquettes et le formulaire. */
    public function label(): string
    {
        return match ($this) {
            self::TaDose    => 'Ta dose',
            self::Portraits => 'Portraits',
            self::Agenda    => 'Agenda',
            self::Parole    => 'Parole',
            self::EcranSon  => 'Écran & son',
            self::Collabs   => 'Collabs',
            self::Bazaart   => 'BazaArt',
        };
    }

    /**
     * Titre de la page rubrique, découpé en deux : la partie en capitales
     * grasses, puis le mot en italique (règle du kit : un seul mot d'accent).
     * L'espace final de la première partie est voulu quand ce sont deux mots
     * distincts (« TA dose ») ; sans espace, le mot est coupé (« PORtraits »).
     *
     * @return array{0: string, 1: string}
     */
    public function titleParts(): array
    {
        return match ($this) {
            self::TaDose    => ['Ta ', 'dose'],
            self::Portraits => ['Por', 'traits'],
            self::Agenda    => ['Agen', 'da'],
            self::Parole    => ['Pa', 'role'],
            self::EcranSon  => ['Écran & ', 'son'],
            self::Collabs   => ['Col', 'labs'],
            self::Bazaart   => ['Baza', 'Art'],
        };
    }

    /** Ce qu'on trouve dans la rubrique (accroche de l'en-tête). */
    public function description(): string
    {
        return match ($this) {
            self::TaDose    => 'Pépites et curation de la semaine.',
            self::Portraits => 'Portraits, CV d\'artistes, comptes à suivre.',
            self::Agenda    => 'Events, ateliers, workshops, résidences.',
            self::Parole    => 'Interviews écrites et vidéo, « On se pose ».',
            self::EcranSon  => 'Films, docus, séries, « À l\'écoute », sets.',
            self::Collabs   => 'Collabs du mois, artistes et marques.',
            self::Bazaart   => 'Annonces, événements, vie de la plateforme.',
        };
    }

    /**
     * Nom de l'« espace » CSS qui porte la couleur de la rubrique.
     * Les couleurs elles-mêmes sont déclarées dans public/css/bazaart-kit.css
     * (section 0) : Ta dose = Piment, Portraits = Bleu Caraïbe, Agenda = Moutarde,
     * Parole = Vert Bwa, Écran & son = Lavande, Collabs = Sauge, BazaArt = Brun.
     */
    public function space(): string
    {
        return 'rubrique-' . $this->value;
    }

    /**
     * Rubriques proposées au public (menu, filtres, formulaire), dans l'ordre
     * de la maquette.
     *
     * @return list<self>
     */
    public static function ordered(): array
    {
        return [self::TaDose, self::Portraits, self::Agenda, self::Parole, self::EcranSon, self::Collabs, self::Bazaart];
    }
}
