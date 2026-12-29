<?php

declare(strict_types=1);

namespace App\DTO\Atelier;

use App\Entity\OpportunityApplication;
use App\Enum\ApplicationStage;
use Symfony\Component\HttpFoundation\Request;

/**
 * Données saisies pour une candidature de « Mon atelier » (ADR-0040) :
 *   - création d'une candidature extérieure (formulaire « Candidature extérieure ») ;
 *   - modification depuis la fiche de travail (étape, date limite et, pour une
 *     candidature extérieure, titre, organisme et lien).
 *
 * Pourquoi un DTO plutôt qu'un formulaire Symfony ? Convention du projet
 * (CLAUDE.md) : les entrées passent par un objet simple, rempli depuis la requête
 * puis validé, avant d'atteindre le service. L'entité n'est jamais remplie
 * directement avec des données non vérifiées.
 *
 * Les notes ont leur propre route (enregistrement automatique) : elles ne passent
 * pas par ce DTO.
 */
final class ApplicationFormData
{
    public string $title = '';
    public ?string $organization = null;
    public ?string $url = null;
    public ?\DateTimeImmutable $personalDeadline = null;
    public ApplicationStage $stage = ApplicationStage::ToStudy;

    /** Vrai si le champ date a été rempli avec une valeur illisible. */
    private bool $invalidDeadline = false;

    /** Vrai si l'étape envoyée n'existe pas (formulaire trafiqué). */
    private bool $invalidStage = false;

    public static function fromRequest(Request $request): self
    {
        $post = $request->request;
        $data = new self();

        $data->title = trim((string) $post->get('title', ''));

        $organization       = trim((string) $post->get('organization', ''));
        $data->organization = $organization !== '' ? $organization : null;

        $url       = trim((string) $post->get('url', ''));
        $data->url = $url !== '' ? self::normalizeUrl($url) : null;

        // <input type="date"> envoie toujours AAAA-MM-JJ. Le « ! » remet l'heure
        // à minuit : la colonne est de type DATE, sans heure.
        $deadline = trim((string) $post->get('personalDeadline', ''));
        if ($deadline !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $deadline);
            if ($parsed === false || $parsed->format('Y-m-d') !== $deadline) {
                $data->invalidDeadline = true;
            } else {
                $data->personalDeadline = $parsed;
            }
        }

        $stage = (string) $post->get('stage', ApplicationStage::ToStudy->value);
        $parsedStage = ApplicationStage::tryFrom($stage);
        if ($parsedStage === null) {
            $data->invalidStage = true;
        } else {
            $data->stage = $parsedStage;
        }

        return $data;
    }

    /**
     * Pré-remplit le formulaire de la fiche de travail avec la candidature.
     */
    public static function fromApplication(OpportunityApplication $application): self
    {
        $data = new self();
        $data->title            = $application->getExternalTitle() ?? '';
        $data->organization     = $application->getExternalOrganization();
        $data->url              = $application->getExternalUrl();
        $data->personalDeadline = $application->getPersonalDeadline();
        $data->stage            = $application->getStage();

        return $data;
    }

    /**
     * Messages d'erreur, en français, prêts à afficher.
     *
     * @param bool $external vrai pour une candidature extérieure : seul ce cas
     *                       exige un titre (une opportunité du catalogue garde
     *                       le titre de sa fiche)
     *
     * @return list<string>
     */
    public function validate(bool $external): array
    {
        $errors = [];

        if ($external) {
            if ($this->title === '') {
                $errors[] = 'Donne un titre à ta candidature (le nom de l\'appel, par exemple).';
            } elseif (mb_strlen($this->title) > OpportunityApplication::TITLE_MAX_LENGTH) {
                $errors[] = 'Le titre ne peut pas dépasser 255 caractères.';
            }

            if ($this->organization !== null && mb_strlen($this->organization) > OpportunityApplication::ORGANIZATION_MAX_LENGTH) {
                $errors[] = 'Le nom de l\'organisme ne peut pas dépasser 255 caractères.';
            }

            if ($this->url !== null) {
                if (mb_strlen($this->url) > OpportunityApplication::URL_MAX_LENGTH) {
                    $errors[] = 'Le lien ne peut pas dépasser 500 caractères.';
                } elseif (
                    // Seuls http et https : le lien est affiché comme un <a href>,
                    // on refuse donc javascript:, data:, ftp:// et compagnie.
                    preg_match('#^https?://#i', $this->url) !== 1
                    || filter_var($this->url, FILTER_VALIDATE_URL) === false
                ) {
                    $errors[] = 'Le lien ne ressemble pas à une adresse web (exemple : https://www.exemple.fr/appel).';
                }
            }
        }

        if ($this->invalidDeadline) {
            $errors[] = 'La date limite n\'est pas une date valide.';
        }

        if ($this->invalidStage) {
            $errors[] = 'Cette étape n\'existe pas.';
        }

        return $errors;
    }

    /**
     * Ajoute https:// à un lien saisi sans protocole (« www.exemple.fr/appel »),
     * pour qu'il soit cliquable. Un lien qui a déjà un protocole est laissé tel
     * quel : la validation refusera ensuite tout ce qui n'est pas http(s).
     */
    private static function normalizeUrl(string $url): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1) {
            return $url;
        }

        return 'https://' . ltrim($url, '/');
    }
}
