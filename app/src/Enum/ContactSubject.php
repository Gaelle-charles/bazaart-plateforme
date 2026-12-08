<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Les sujets proposés dans la liste déroulante du formulaire de contact.
 *
 * POURQUOI UN ENUM ?
 * La liste des sujets est fermée : la personne choisit parmi nos propositions,
 * elle ne saisit pas de texte libre. Un enum garantit qu'une valeur reçue du
 * navigateur est bien l'une des nôtres (tryFrom() renvoie null sinon), et
 * rassemble au même endroit la valeur technique et le libellé affiché.
 *
 * Un seul formulaire sert à tout : la page Accompagnement y renvoie avec
 * ?sujet=accompagnement, ce qui présélectionne le bon sujet.
 */
enum ContactSubject: string
{
    case Accompagnement = 'accompagnement';
    case Partenariat    = 'partenariat';
    case Adhesion       = 'adhesion';
    case Formations     = 'formations';
    case Evenements     = 'evenements';
    case Presse         = 'presse';
    case Technique      = 'technique';
    case Autre          = 'autre';

    /** Libellé affiché dans la liste déroulante et dans l'objet de l'e-mail. */
    public function label(): string
    {
        return match ($this) {
            self::Accompagnement => 'Accompagnement / ingénierie culturelle',
            self::Partenariat    => 'Partenariat',
            self::Adhesion       => 'Adhésion à l\'association',
            self::Formations     => 'Formations',
            self::Evenements     => 'Événements',
            self::Presse         => 'Presse / média',
            self::Technique      => 'Problème technique sur le site',
            self::Autre          => 'Autre',
        };
    }
}
