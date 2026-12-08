<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Tri (ou filtre) de la liste « Derniers sujets » sur l'accueil du forum.
 *
 * Ce sont les trois pilules de la maquette (annexe C du kit) :
 *   RÉCENTS · POPULAIRES · SANS RÉPONSE
 *
 * La valeur « backed » de chaque case est celle qu'on lit dans l'URL :
 *   /forum?tri=recents | /forum?tri=populaires | /forum?tri=sans-reponse
 * On a choisi des valeurs en français parce qu'elles sont VISIBLES par les
 * membres dans la barre d'adresse (le code, lui, reste en anglais).
 *
 * Pourquoi un enum plutôt qu'un simple `if ($tri === 'populaires')` ?
 *   - La VALIDATION est centralisée ici (fromQuery) : le contrôleur reste fin,
 *     et aucune valeur arbitraire venue de l'URL n'atteint le repository.
 *   - Le repository fait un `match` exhaustif : si on ajoute un quatrième tri,
 *     PHPStan signalera tous les endroits à compléter.
 *   - Le gabarit Twig boucle sur ForumThreadSort::cases() pour dessiner les
 *     pilules : libellés et valeurs d'URL ne sont écrits qu'à un seul endroit.
 */
enum ForumThreadSort: string
{
    /** Activité la plus récente d'abord (comportement historique de la page). */
    case RECENT = 'recents';

    /** Les sujets qui ont le plus de réponses d'abord. */
    case POPULAR = 'populaires';

    /** Uniquement les sujets qui n'ont encore reçu aucune réponse. */
    case UNANSWERED = 'sans-reponse';

    /**
     * Convertit la valeur brute du paramètre d'URL `tri` en tri valide.
     *
     * Règle : toute valeur absente, vide ou inconnue (`?tri=nimportequoi`)
     * retombe sur RECENT. On ne renvoie donc jamais d'erreur à un membre qui
     * aurait un vieux lien ou une faute de frappe : il voit la liste par défaut.
     *
     * tryFrom() est la méthode native des enums « backed » : elle renvoie le
     * case correspondant, ou null si la valeur n'existe pas (là où from()
     * lèverait une exception).
     */
    public static function fromQuery(?string $value): self
    {
        return self::tryFrom($value ?? '') ?? self::RECENT;
    }

    /**
     * Libellé de la pilule (le CSS du kit le passe en capitales).
     *
     * Utilisation Twig : {{ sort.label() }}
     */
    public function label(): string
    {
        return match ($this) {
            self::RECENT     => 'Récents',
            self::POPULAR    => 'Populaires',
            self::UNANSWERED => 'Sans réponse',
        };
    }
}
