<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ApplicationStage;
use App\Repository\OpportunityApplicationRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une candidature suivie dans « Mon atelier » (ADR-0040 §3).
 *
 * Deux origines possibles :
 *   - une opportunité du catalogue Bazaart : $resource est renseigné (cœur sur la
 *     fiche ou swipe droite sur l'accueil) ;
 *   - une candidature extérieure, trouvée ailleurs : $resource est vide et
 *     $externalTitle (avec, au choix, l'organisme et le lien) décrit l'appel.
 *
 * Cette entité REMPLACE ResourceFavorite : un favori n'était qu'une candidature à
 * l'étape « À étudier ». La migration Version20261217205550 recopie les favoris
 * existants ici.
 *
 * Champs prévus par l'ADR mais ajoutés dans les lots suivants (une migration
 * chacun, quand la fonction arrive) : le projet de rattachement et les montants
 * (lot 2), l'activation des rappels (lot 4).
 *
 * Contraintes en base (posées par la migration) :
 *   - unicité (user_id, resource_id) : on ne retient pas deux fois la même
 *     opportunité. PostgreSQL ne compare pas les NULL entre eux, donc plusieurs
 *     candidatures extérieures (resource_id NULL) restent possibles ;
 *   - CHECK : resource_id ou external_title doit être renseigné. Doctrine ne sait
 *     pas décrire un CHECK dans le mapping ; il est écrit à la main dans la
 *     migration, et la même règle est vérifiée en PHP (AtelierService).
 */
#[ORM\Entity(repositoryClass: OpportunityApplicationRepository::class)]
#[ORM\Table(name: 'opportunity_applications')]
#[ORM\UniqueConstraint(name: 'uniq_application_user_resource', columns: ['user_id', 'resource_id'])]
// Index pour la requête la plus fréquente : « les candidatures de cet artiste,
// rangées par étape » (Kanban, vue d'ensemble, tuile du tableau de bord).
#[ORM\Index(name: 'idx_application_user_stage', columns: ['user_id', 'stage'])]
#[ORM\HasLifecycleCallbacks]
class OpportunityApplication
{
    /** Longueur maximale du titre d'une candidature extérieure. */
    public const TITLE_MAX_LENGTH = 255;

    /** Longueur maximale du nom de l'organisme. */
    public const ORGANIZATION_MAX_LENGTH = 255;

    /** Longueur maximale du lien (même limite que Resource::applicationUrl). */
    public const URL_MAX_LENGTH = 500;

    /**
     * Longueur maximale des notes : environ 20 pages de texte. Les notes sont
     * enregistrées automatiquement à chaque pause de frappe ; la limite évite
     * qu'un collage accidentel énorme ne remplisse la base.
     */
    public const NOTES_MAX_LENGTH = 50000;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    /**
     * L'artiste. CASCADE : si le compte est supprimé en base, ses candidatures
     * partent avec lui (ce sont ses données personnelles).
     *
     * ⚠️ L'anonymisation RGPD ne supprime PAS la ligne users (elle la modifie) :
     * RgpdService::anonymizeUser() supprime donc explicitement les candidatures.
     */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /**
     * L'opportunité du catalogue, ou null pour une candidature extérieure.
     *
     * RESTRICT et non CASCADE : supprimer une opportunité effacerait sans
     * prévenir les notes et le suivi des artistes qui l'ont retenue. Le code ne
     * supprime jamais une ressource (on l'archive via son statut) ; si un jour une
     * suppression devient nécessaire, la base obligera à décider d'abord quoi
     * faire de ces candidatures (les transformer en candidatures extérieures, par
     * exemple). SET NULL est impossible : la candidature n'aurait plus de titre et
     * violerait le CHECK ci-dessus.
     */
    #[ORM\ManyToOne(targetEntity: Resource::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Resource $resource = null;

    /** Titre de l'appel, pour une candidature extérieure seulement. */
    #[ORM\Column(type: 'string', length: self::TITLE_MAX_LENGTH, nullable: true)]
    private ?string $externalTitle = null;

    /** Organisme qui porte l'appel, pour une candidature extérieure (facultatif). */
    #[ORM\Column(type: 'string', length: self::ORGANIZATION_MAX_LENGTH, nullable: true)]
    private ?string $externalOrganization = null;

    /** Lien vers l'appel, pour une candidature extérieure (facultatif). */
    #[ORM\Column(type: 'string', length: self::URL_MAX_LENGTH, nullable: true)]
    private ?string $externalUrl = null;

    #[ORM\Column(type: 'string', length: 20, enumType: ApplicationStage::class)]
    private ApplicationStage $stage = ApplicationStage::ToStudy;

    /**
     * Date limite saisie par l'artiste.
     *   - Candidature extérieure : c'est LA date limite de l'appel.
     *   - Opportunité du catalogue : facultative, pour une fiche sans date ou pour
     *     se fixer une échéance plus tôt que la date officielle.
     * Voir getEffectiveDeadline() pour la date réellement affichée.
     */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $personalDeadline = null;

    /** Notes libres de l'artiste, enregistrées automatiquement (fiche de travail). */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $notes = null;

    /**
     * Ordre dans la colonne du Kanban (0 = en haut). Recalculé pour toute la
     * colonne à chaque glisser-déposer (AtelierService::moveApplication()).
     */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $position = 0;

    /** Date du premier passage à « Déposée » (utile pour les statistiques de l'année). */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $submittedAt = null;

    /** Date de passage à une étape de clôture ; remise à null si on la rouvre. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(User $user)
    {
        $this->user      = $user;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    /**
     * Met à jour updatedAt à chaque modification.
     *
     * PreUpdate n'est appelé par Doctrine que si un champ a réellement changé :
     * un enregistrement automatique des notes sans modification ne touche pas
     * la date.
     */
    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    // ─── Règles métier ─────────────────────────────────────────────────────

    /** Vrai pour une candidature trouvée hors du catalogue Bazaart. */
    public function isExternal(): bool
    {
        return $this->resource === null;
    }

    /**
     * Titre à afficher, quelle que soit l'origine.
     *
     * Pour une opportunité du catalogue on lit toujours le titre de la fiche :
     * si l'équipe le corrige, l'atelier affiche la version corrigée.
     */
    public function getDisplayTitle(): string
    {
        if ($this->resource !== null) {
            return $this->resource->getTitle();
        }

        return $this->externalTitle ?? '';
    }

    /** Organisme à afficher, ou null s'il n'est pas connu. */
    public function getDisplayOrganization(): ?string
    {
        if ($this->resource !== null) {
            return $this->resource->getOrganization()?->getName();
        }

        return $this->externalOrganization;
    }

    /**
     * Lien officiel de l'appel : page de dépôt si connue, sinon page de
     * présentation. Pour une candidature extérieure, le lien saisi.
     */
    public function getOfficialUrl(): ?string
    {
        $url = $this->resource !== null
            ? $this->resource->getApplicationUrl() ?? $this->resource->getExternalUrlNormalized()
            : $this->externalUrl;

        // Le lien finit dans un <a href>. Les liens du catalogue viennent parfois
        // de la collecte automatique ou de l'IA : on n'affiche que http(s), jamais
        // un « javascript: » qui se serait glissé dans les données.
        return $url !== null && preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    /** Date limite officielle de la fiche du catalogue (null pour une candidature extérieure). */
    public function getOfficialDeadline(): ?\DateTimeImmutable
    {
        $deadline = $this->resource?->getDeadline();
        if ($deadline === null) {
            return null;
        }

        // Resource::$deadline est une date « mutable » (type Doctrine 'date') :
        // on la convertit pour ne manipuler que des DateTimeImmutable dans l'atelier.
        return \DateTimeImmutable::createFromInterface($deadline);
    }

    /**
     * Date limite qui compte pour l'artiste : la plus proche entre son échéance
     * personnelle et la date officielle. C'est elle qu'affichent le Kanban, la vue
     * d'ensemble et la tuile du tableau de bord.
     */
    public function getEffectiveDeadline(): ?\DateTimeImmutable
    {
        $official = $this->getOfficialDeadline();
        $personal = $this->personalDeadline;

        if ($official === null || $personal === null) {
            return $personal ?? $official;
        }

        return $personal < $official ? $personal : $official;
    }

    /**
     * Nombre de jours avant la date limite effective (négatif si dépassée),
     * ou null sans date. $today doit être une date à minuit (fuseau du projet).
     */
    public function daysUntilDeadline(\DateTimeImmutable $today): ?int
    {
        $deadline = $this->getEffectiveDeadline();
        if ($deadline === null) {
            return null;
        }

        $diff = $today->setTime(0, 0)->diff($deadline->setTime(0, 0));

        return $diff->invert === 1 ? -(int) $diff->days : (int) $diff->days;
    }

    /**
     * Vrai si la candidature contient du travail de l'artiste.
     *
     * Retirer le cœur d'une telle candidature demande une confirmation
     * (ADR-0040 §4) : on ne détruit pas en silence des notes ou un suivi.
     * Les tâches, documents, projet et montants s'ajouteront ici avec leurs lots.
     */
    public function hasWork(): bool
    {
        return $this->stage !== ApplicationStage::ToStudy
            || $this->personalDeadline !== null
            || trim($this->notes ?? '') !== '';
    }

    /**
     * Change l'étape et tient à jour les dates de dépôt et de clôture.
     *
     * Toujours passer par cette méthode (et non un simple setter) pour que
     * submittedAt et closedAt restent cohérents avec l'étape.
     */
    public function changeStage(ApplicationStage $stage, \DateTimeImmutable $now): void
    {
        if ($stage === $this->stage) {
            return;
        }

        $this->stage = $stage;

        // On garde la PREMIÈRE date de dépôt : revenir en préparation puis
        // redéposer ne doit pas fausser les statistiques.
        if ($stage === ApplicationStage::Submitted && $this->submittedAt === null) {
            $this->submittedAt = $now;
        }

        $this->closedAt = $stage->isClosed() ? $now : null;
    }

    // ─── Getters / Setters ─────────────────────────────────────────────────

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getResource(): ?Resource
    {
        return $this->resource;
    }

    public function setResource(?Resource $resource): static
    {
        $this->resource = $resource;

        return $this;
    }

    public function getExternalTitle(): ?string
    {
        return $this->externalTitle;
    }

    public function setExternalTitle(?string $externalTitle): static
    {
        $this->externalTitle = $externalTitle;

        return $this;
    }

    public function getExternalOrganization(): ?string
    {
        return $this->externalOrganization;
    }

    public function setExternalOrganization(?string $externalOrganization): static
    {
        $this->externalOrganization = $externalOrganization;

        return $this;
    }

    public function getExternalUrl(): ?string
    {
        return $this->externalUrl;
    }

    public function setExternalUrl(?string $externalUrl): static
    {
        $this->externalUrl = $externalUrl;

        return $this;
    }

    public function getStage(): ApplicationStage
    {
        return $this->stage;
    }

    public function getPersonalDeadline(): ?\DateTimeImmutable
    {
        return $this->personalDeadline;
    }

    public function setPersonalDeadline(?\DateTimeImmutable $personalDeadline): static
    {
        $this->personalDeadline = $personalDeadline;

        return $this;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): static
    {
        $this->notes = $notes;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function getSubmittedAt(): ?\DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function getClosedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
