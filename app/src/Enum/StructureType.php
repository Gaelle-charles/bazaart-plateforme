<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * StructureType : type de structure déclaré dans la demande de compte structure
 * (ADR-0046, D8). Sert à l'équipe Bazaart pour examiner la demande.
 *
 * Backed enum 'string' : la valeur (ex. 'association') est stockée telle quelle en BDD
 * (organization_profiles.structure_type, VARCHAR(30)), lisible en SQL brut. Doctrine
 * convertit grâce à `enumType: StructureType::class` dans le mapping de l'entité.
 *
 * ⚠️ Ne jamais renommer une valeur sans migration de données.
 *
 * Ordre des cases = ordre d'affichage dans la liste déroulante du formulaire.
 * Libellés sans tiret long ni demi-cadratin (règle éditoriale, cf. LegalStatus).
 *
 * La plus longue valeur fait 21 caractères (collective_or_company,
 * training_organisation) : VARCHAR(30) laisse de la marge pour un ajout futur.
 */
enum StructureType: string
{
    case Association = 'association';
    case Cooperative = 'cooperative';
    case CollectiveOrCompany = 'collective_or_company';
    case Gallery = 'gallery';
    case Venue = 'venue';
    case Festival = 'festival';
    case ResidencyCentre = 'residency_centre';
    case TrainingOrganisation = 'training_organisation';
    case PublicInstitution = 'public_institution';
    case Other = 'other';

    /** Libellé français affiché dans le formulaire et dans l'administration. */
    public function label(): string
    {
        return match ($this) {
            self::Association          => 'Association',
            self::Cooperative          => 'Coopérative',
            self::CollectiveOrCompany  => 'Collectif ou compagnie',
            self::Gallery              => 'Galerie',
            self::Venue                => 'Lieu de diffusion (salle, tiers-lieu…)',
            self::Festival             => 'Festival',
            self::ResidencyCentre      => 'Centre de résidence',
            self::TrainingOrganisation => 'Organisme de formation',
            self::PublicInstitution    => 'Institution publique',
            self::Other                => 'Autre',
        };
    }
}
