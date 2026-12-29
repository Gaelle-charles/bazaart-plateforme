<?php

declare(strict_types=1);

namespace App\DTO\Structure;

use App\Entity\OrganizationProfile;
use App\Enum\StructureType;
use Symfony\Component\HttpFoundation\Request;

/**
 * Données du formulaire de demande de compte structure (/structure/register, ADR-0046).
 *
 * fromRequest() lit et nettoie la saisie, validate() renvoie la liste des erreurs
 * (vide si tout va bien). En cas d'erreur, le contrôleur réaffiche le formulaire
 * avec ces valeurs : rien de ce qui a été saisi n'est perdu.
 *
 * Les deux écritures du profil d'organisation passent par ce DTO, donc par la même
 * validation :
 *   - la demande de compte structure (StructureController, puis
 *     StructureService::applyAsStructure()) ;
 *   - la modification du profil par une structure validée (/profile/organization/edit,
 *     OrganizationProfileController, puis OrganizationProfileService::saveProfile()).
 *
 * Pourquoi un DTO plutôt qu'un formulaire Symfony ? Convention du projet (CLAUDE.md,
 * même modèle que App\DTO\Atelier\ApplicationFormData) : les entrées passent par un
 * objet simple, rempli depuis la requête puis validé, avant d'atteindre le service.
 * L'entité n'est jamais remplie directement avec des données non vérifiées.
 *
 * Les longueurs maximales suivent les colonnes de organization_profiles : sans elles,
 * une saisie trop longue provoquerait une erreur 500 au flush() au lieu d'un message.
 * Même raison pour le contrôle de l'encodage (UTF-8 valide, sans octet NUL) : voir
 * validate().
 */
final class StructureApplicationData
{
    /** Colonne organization_profiles.name, VARCHAR(200). */
    public const int NAME_MAX_LENGTH          = 200;
    /** Colonne organization_profiles.contact_email, VARCHAR(180). */
    public const int CONTACT_EMAIL_MAX_LENGTH = 180;
    /**
     * Colonne organization_profiles.description, de type TEXT (sans limite en base) :
     * 5 000 caractères est une borne métier, suffisante pour examiner une demande.
     */
    public const int DESCRIPTION_MAX_LENGTH   = 5000;
    /** Colonne organization_profiles.website_url, VARCHAR(255). */
    public const int WEBSITE_URL_MAX_LENGTH   = 255;
    /** Colonne organization_profiles.location, VARCHAR(150). */
    public const int LOCATION_MAX_LENGTH      = 150;

    /** Nom de la structure (obligatoire). */
    public string $name = '';
    /** Type de structure (obligatoire, liste déroulante, ADR-0046 D8). */
    public ?StructureType $structureType = null;
    /** Email de contact pour l'équipe Bazaart (obligatoire, différent de l'email de connexion). */
    public string $contactEmail = '';
    /** SIRET tel que saisi (espaces et tirets acceptés), ou null s'il est laissé vide. */
    public ?string $siret = null;
    public ?string $description = null;
    /** Site web, avec https:// ajouté s'il manquait, ou null. */
    public ?string $websiteUrl = null;
    public ?string $location = null;
    /** Case « J'ai compris » de l'avertissement de conversion (D7). */
    public bool $conversionConsent = false;

    /** Vrai si le formulaire a envoyé un type qui n'existe pas (formulaire trafiqué). */
    private bool $invalidStructureType = false;

    /**
     * Lit le formulaire envoyé (POST). Chaque champ est nettoyé (trim) ; un champ
     * facultatif laissé vide devient null.
     *
     * getString() et getBoolean() répondent 400 (BadRequestException) si un champ
     * arrive sous forme de tableau (name[]=…) : un formulaire trafiqué n'atteint
     * jamais la validation.
     */
    public static function fromRequest(Request $request): self
    {
        $input = $request->request;
        $data = new self();

        $data->name = trim($input->getString('name'));

        // Liste blanche : seules les valeurs de StructureType sont acceptées. Une valeur
        // inconnue est mémorisée pour afficher un message précis (et pas « Choisissez… »).
        $rawType = trim($input->getString('structureType'));
        $data->structureType = StructureType::tryFrom($rawType);
        $data->invalidStructureType = $rawType !== '' && $data->structureType === null;

        $data->contactEmail = trim($input->getString('contactEmail'));

        $siret = trim($input->getString('siret'));
        $data->siret = $siret !== '' ? $siret : null;

        $description = trim($input->getString('description'));
        $data->description = $description !== '' ? $description : null;

        $url = trim($input->getString('websiteUrl'));
        $data->websiteUrl = $url !== '' ? self::normalizeUrl($url) : null;

        $location = trim($input->getString('location'));
        $data->location = $location !== '' ? $location : null;

        // Case à cocher : absente du POST quand elle n'est pas cochée, donc false.
        // Valeurs comprises comme « cochée » : "1", "on", "true", "yes".
        $data->conversionConsent = $input->getBoolean('conversionConsent');

        return $data;
    }

    /** Pré-remplissage depuis un profil existant (renvoi après refus, profil déjà créé). */
    public static function fromProfile(?OrganizationProfile $profile): self
    {
        $data = new self();
        if ($profile === null) {
            return $data;
        }

        // OrganizationProfile::$name n'a pas de valeur par défaut : un profil chargé
        // depuis la base l'a toujours, car la colonne est NOT NULL.
        $data->name          = $profile->getName();
        $data->structureType = $profile->getStructureType();
        $data->contactEmail  = $profile->getContactEmail() ?? '';
        $data->siret         = $profile->getSiret();
        $data->description   = $profile->getDescription();
        $data->websiteUrl    = $profile->getWebsiteUrl();
        $data->location      = $profile->getLocation();

        // La case de conversion n'est jamais pré-cochée : elle se coche à chaque envoi.

        return $data;
    }

    /**
     * @param bool $requireConversionConsent vrai pour un compte artiste (D7)
     *
     * @return list<string> messages d'erreur en français, vides si tout va bien
     */
    public function validate(bool $requireConversionConsent): array
    {
        $errors = [];

        // Encodage, avant les longueurs : PHP garde tels quels les octets du corps de la
        // requête. Une saisie qui n'est pas de l'UTF-8 valide (requête fabriquée : un
        // navigateur envoie toujours de l'UTF-8 depuis une page UTF-8) serait refusée
        // par PostgreSQL au flush() (SQLSTATE 22021, « invalid byte sequence for
        // encoding UTF8 »), d'où une erreur 500 au lieu d'un message. mb_strlen() ne
        // la repère pas : il compte chaque octet illisible comme un caractère.
        // L'octet NUL est refusé aussi : pdo_pgsql couperait la valeur à cet endroit
        // sans rien dire. Un seul message (break), même si plusieurs champs sont
        // touchés ; les autres contrôles continuent, pour tout afficher en une fois.
        foreach ([$this->name, $this->contactEmail, $this->siret, $this->description, $this->websiteUrl, $this->location] as $value) {
            if ($value !== null && (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0"))) {
                $errors[] = 'Le formulaire contient des caractères non reconnus. Merci de corriger votre saisie.';
                break;
            }
        }

        // mb_strlen() compte des caractères, comme PostgreSQL pour un VARCHAR(n) :
        // « é » compte pour un, même s'il occupe deux octets.
        if ($this->name === '') {
            $errors[] = 'Le nom de la structure est obligatoire.';
        } elseif (mb_strlen($this->name) > self::NAME_MAX_LENGTH) {
            $errors[] = 'Le nom de la structure ne peut pas dépasser 200 caractères.';
        }

        if ($this->invalidStructureType) {
            $errors[] = 'Ce type de structure n\'existe pas.';
        } elseif ($this->structureType === null) {
            $errors[] = 'Choisissez le type de votre structure.';
        }

        if ($this->contactEmail === '') {
            $errors[] = 'L\'adresse email de contact est obligatoire.';
        } elseif (
            mb_strlen($this->contactEmail) > self::CONTACT_EMAIL_MAX_LENGTH
            || filter_var($this->contactEmail, FILTER_VALIDATE_EMAIL) === false
        ) {
            $errors[] = 'L\'adresse email de contact n\'est pas valide.';
        }

        // Même règle qu'avant ADR-0046 (ancienne validation de StructureService) :
        // 14 chiffres une fois les espaces et les tirets retirés.
        // OrganizationProfile::setSiret() nettoie déjà à l'enregistrement.
        if ($this->siret !== null && strlen((string) preg_replace('/\D/', '', $this->siret)) !== 14) {
            $errors[] = 'Le numéro SIRET doit contenir exactement 14 chiffres.';
        }

        if ($this->description !== null && mb_strlen($this->description) > self::DESCRIPTION_MAX_LENGTH) {
            $errors[] = 'La description ne peut pas dépasser 5 000 caractères.';
        }

        if ($this->websiteUrl !== null) {
            if (mb_strlen($this->websiteUrl) > self::WEBSITE_URL_MAX_LENGTH) {
                $errors[] = 'L\'adresse du site web ne peut pas dépasser 255 caractères.';
            } elseif (
                // Seuls http et https : le lien est affiché comme un <a href>, on refuse
                // donc javascript:, data:, ftp:// et compagnie.
                preg_match('#^https?://#i', $this->websiteUrl) !== 1
                || filter_var($this->websiteUrl, FILTER_VALIDATE_URL) === false
            ) {
                $errors[] = 'L\'adresse du site web ne ressemble pas à une adresse web (exemple : https://www.mastructure.fr).';
            }
        }

        if ($this->location !== null && mb_strlen($this->location) > self::LOCATION_MAX_LENGTH) {
            $errors[] = 'La localisation ne peut pas dépasser 150 caractères.';
        }

        // Un artiste qui demande un compte structure perdra ROLE_ARTIST à la validation
        // (règle « Structure seulement ») : il doit cocher la case pour le confirmer.
        if ($requireConversionConsent && !$this->conversionConsent) {
            $errors[] = 'Cochez la case pour confirmer que ce compte ne sera plus un compte artiste si votre demande est acceptée.';
        }

        return $errors;
    }

    /**
     * Recopie les champs saisis dans le profil, sans flush.
     *
     * À appeler seulement après un validate() sans erreur. Sert aux deux écritures du
     * profil (StructureService::applyAsStructure() et OrganizationProfileService::saveProfile()),
     * pour qu'elles enregistrent exactement les mêmes champs.
     *
     * Ne touche ni aux dates de la demande (structureApplicationAt, structureRejectedAt),
     * ni au logo, ni au statut partenaire, ni aux rôles : ces décisions restent dans
     * les services. La case de conversion n'est pas stockée.
     */
    public function applyTo(OrganizationProfile $profile): void
    {
        $profile
            ->setName($this->name)
            ->setStructureType($this->structureType)
            ->setContactEmail($this->contactEmail)
            ->setSiret($this->siret)          // setSiret() retire déjà espaces et tirets
            ->setDescription($this->description)
            ->setWebsiteUrl($this->websiteUrl)
            ->setLocation($this->location);
    }

    /**
     * Ajoute https:// quand le schéma manque (« www.mastructure.fr »), pour que le
     * lien soit cliquable. Même règle que ApplicationFormData : un lien qui a déjà un
     * schéma est laissé tel quel, et validate() refuse tout ce qui n'est pas http(s).
     */
    private static function normalizeUrl(string $url): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1) {
            return $url;
        }

        return 'https://' . ltrim($url, '/');
    }
}
