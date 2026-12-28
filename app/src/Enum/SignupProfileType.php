<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * SignupProfileType : choix fait sur la page d'inscription (ADR-0044, D1 et D2).
 *
 * Deux choix sont proposés : « Artiste » (par défaut) et « Structure ». Le libellé
 * affiché dit « Structure » (Gaëlle parle d'« artiste ou structure »), mais la valeur
 * technique reste 'organisation' : c'est elle que portent le champ caché profile_type
 * et l'adresse (?profil=organisation). Ne pas la renommer, sinon les liens déjà
 * partagés vers /register?profil=organisation perdraient la présélection.
 *
 * Exception à la convention « valeurs en anglais » : ce sont les valeurs déjà envoyées
 * par le formulaire (champ caché profile_type) et visibles dans l'adresse
 * (?profil=organisation). Non stocké en base : à l'inscription, le choix
 * « Structure » se traduit par User::$structureRequestedAt et par des rôles vides.
 */
enum SignupProfileType: string
{
    case Artist = 'artiste';
    case Organisation = 'organisation';

    /**
     * Liste blanche : seule la valeur exacte 'organisation' donne Organisation.
     * Toute autre valeur, ou l'absence de valeur, donne Artist (défaut ADR-0029).
     *
     * Exemples : 'organisation' → Organisation ; 'artiste', '', 'admin',
     * 'Organisation' (majuscule) ou null → Artist.
     */
    public static function fromRequestValue(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Artist;
    }
}
