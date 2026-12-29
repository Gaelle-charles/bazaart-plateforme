<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\CourseEventMode;
use App\Enum\CourseLevel;
use App\Enum\CourseType;
use App\Repository\CourseRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Course — La formation complète sur la plateforme Bazaart.
 *
 * Une formation est la brique de contenu principale du module Formation (CDC V3 §5.7).
 * Elle regroupe :
 *   - Des informations de présentation (titre, sous-titre, description, visuels)
 *   - Des informations sur le formateur
 *   - Un catalogue de modules (CourseModule) contenant des leçons (Lesson)
 *   - Une liste d'inscriptions (CourseEnrollment) pour le suivi des apprenants
 *
 * Cycle de vie :
 *   is_published = false  → formation en construction, ou retirée du site : invisible
 *                           publiquement (ses inscrits, eux, gardent leur accès)
 *   is_published = true   → publiée, accessible aux inscrits (et en preview pour isFreePreview)
 *
 * Le slug est généré par CourseService::generateSlug() — jamais dans l'entité,
 * pour respecter le principe "thin entity" et permettre la gestion des doublons.
 *
 * Intégration vidéo :
 *   - trailerVideoUrl : URL iframe pour le teaser (YouTube, Vimeo, Bunny Stream embed)
 *   - Les vidéos de leçons individuelles sont dans Lesson.videoBunnyId / videoUrl
 */
#[ORM\Entity(repositoryClass: CourseRepository::class)]
#[ORM\Table(name: 'courses')]
#[ORM\HasLifecycleCallbacks]
class Course
{
    // ─── Identifiant ──────────────────────────────────────────────────────────

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    // ─── Identifiants et métadonnées ──────────────────────────────────────────

    /**
     * Slug URL-friendly unique, ex : "initiation-musique-afrobeats".
     * Généré depuis le titre par CourseService::generateSlug().
     * Unique en base pour éviter les collisions de routes /formations/{slug}.
     *
     * length: 255 = cohérent avec les autres slugs du projet (ForumThread).
     */
    #[ORM\Column(type: 'string', length: 255, unique: true, nullable: false)]
    private string $slug;

    /**
     * Titre principal affiché sur la page de vente et dans le catalogue.
     * Ex : "Introduction à la musique afrobeats : rythme et composition"
     */
    #[ORM\Column(type: 'string', length: 255, nullable: false)]
    private string $title;

    /**
     * Accroche courte sous le titre principal (optionnelle).
     * Ex : "Apprends les bases des percussions et de la production en 5 semaines"
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $subtitle = null;

    /**
     * Description complète de la formation (objectifs, programme, public cible).
     * Type text = pas de limite de longueur côté base.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    // ─── Visuels et médias ────────────────────────────────────────────────────

    /**
     * Chemin relatif de l'image de couverture (thumbnail du catalogue).
     * Ex : "uploads/courses/covers/afrobeats-cover.jpg"
     * null si aucune image uploadée (affichage d'un placeholder côté Twig).
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $coverImage = null;

    /**
     * URL du trailer/teaser vidéo de la formation.
     * Accepte les URLs iframe : YouTube embed, Vimeo embed, Bunny Stream embed.
     * Ex : "https://iframe.mediadelivery.net/embed/123456/video-id"
     * length: 500 pour les URLs signées Bunny qui peuvent être longues.
     */
    #[ORM\Column(type: 'string', length: 500, nullable: true)]
    private ?string $trailerVideoUrl = null;

    // ─── Informations sur le formateur ────────────────────────────────────────

    /**
     * Nom affiché du formateur / de la formatrice.
     * Ex : "Wendie Zahibo" ou "Collectif Goumies_créatives"
     * Champ libre pour permettre des noms de collectif ou de scène.
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $instructorName = null;

    /**
     * Biographie courte du formateur, présentée sur la page de la formation.
     * Type text pour permettre un contenu plus long (parcours, références).
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $instructorBio = null;

    /**
     * Chemin relatif de la photo de profil du formateur.
     * Ex : "uploads/courses/instructors/wendie-zahibo.jpg"
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $instructorAvatar = null;

    // ─── Caractéristiques pédagogiques ────────────────────────────────────────

    /**
     * Durée totale de la formation en minutes (somme des durées des leçons).
     * Calculée manuellement par l'admin via CourseService::recalculateDuration().
     * Nullable car elle peut ne pas être encore calculée lors de la création.
     *
     * Pourquoi stocker et ne pas calculer à la volée ?
     * Ça évite une jointure récursive coûteuse (Course → Modules → Lessons)
     * à chaque affichage du catalogue. Une dénormalisation acceptable.
     */
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $durationMinutesTotal = null;

    /**
     * Niveau requis pour suivre la formation — cf. App\Enum\CourseLevel.
     *
     * Doctrine stocke la valeur backing string de l'enum : 'beginner', etc.
     * Le paramètre enumType indique à Doctrine de reconstruire l'enum à la lecture.
     * Default : BEGINNER (le niveau le plus accessible = comportement par défaut sûr).
     */
    #[ORM\Column(type: 'string', length: 20, enumType: CourseLevel::class, options: ['default' => 'beginner'])]
    private CourseLevel $level = CourseLevel::BEGINNER;

    // ─── Tarification et intégration Stripe ──────────────────────────────────

    /**
     * Prix de la formation en centimes d'euro (ex : 2900 = 29,00€).
     *
     * Pourquoi des centimes ?
     *   Stripe travaille en centimes (montant entier), et stocker en centimes
     *   évite totalement les erreurs d'arrondi liées aux nombres à virgule flottante
     *   (ex : 9.9 * 100 = 989.9999... en float PHP/JavaScript).
     *
     * null = formation gratuite ou prix non encore défini par l'admin.
     * 0    = formation explicitement gratuite.
     */
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $priceInCents = null;

    /**
     * ID du produit Stripe correspondant à cette formation (ex : "prod_xxx").
     *
     * Créé automatiquement via StripeService::createOrUpdateCourseProduct()
     * lorsque l'admin définit un prix et publie la formation.
     *
     * Un Product Stripe regroupe les métadonnées de la formation (nom, description).
     * Il peut avoir plusieurs Price associés si le prix évolue (un Price est immuable).
     *
     * null = aucun produit Stripe créé encore (formation sans prix ou gratuite).
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $stripeProductId = null;

    /**
     * ID du prix Stripe (Price) actif pour cette formation (ex : "price_xxx").
     *
     * Stripe ne permet pas de modifier un Price existant (immutabilité by design).
     * Si l'admin change le prix, on crée un nouveau Price et on met à jour cet ID.
     * L'ancien Price est archivé côté Stripe (inactive=true) mais jamais supprimé.
     *
     * null = pas de Price Stripe actif (formation gratuite ou en attente de configuration).
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $stripePriceId = null;

    // ─── Type de formation et champs événement ────────────────────────────────

    /**
     * Type de la formation : CONTENU (modules/leçons) ou EVENEMENT (visio/présentiel).
     *
     * NOT NULL avec valeur par défaut 'content' : toutes les formations existantes
     * au moment de la migration deviennent automatiquement de type CONTENU sans
     * qu'aucune donnée ne soit perdue.
     *
     * Ce champ gouverne l'affichage du formulaire admin :
     *   - CONTENU   → sections modules et leçons visibles
     *   - EVENEMENT → section événement (dates, mode, lieu/lien, capacité) visible
     *
     * Doctrine stocke la valeur backing string : 'content' ou 'event'.
     * enumType: CourseType::class indique à Doctrine de reconstruire l'enum à la lecture.
     */
    #[ORM\Column(type: 'string', length: 20, enumType: CourseType::class, options: ['default' => 'content'])]
    private CourseType $type = CourseType::CONTENU;

    /**
     * Mode de l'événement (uniquement pour type EVENEMENT) : VISIO ou PRESENTIEL.
     *
     * nullable: true — ce champ n'a de sens que pour les formations-événements.
     * Pour les formations de type CONTENU, il restera toujours null.
     *
     * La validation métier (CourseEventValidationService) vérifie que ce champ
     * est renseigné lorsque type = EVENEMENT.
     */
    #[ORM\Column(type: 'string', length: 20, enumType: CourseEventMode::class, nullable: true)]
    private ?CourseEventMode $eventMode = null;

    /**
     * Date et heure de début de l'événement.
     *
     * nullable: true — optionnel pour les formations CONTENU, attendu pour EVENEMENT.
     * Stocké en UTC en base (DateTime sans timezone) — afficher en heure locale côté Twig.
     *
     * Règle de cohérence : eventStartAt doit être avant eventEndAt (vérifié en validation).
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $eventStartAt = null;

    /**
     * Date et heure de fin de l'événement.
     *
     * nullable: true — même logique que eventStartAt.
     * Si eventEndAt est renseigné, eventStartAt DOIT l'être aussi.
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $eventEndAt = null;

    /**
     * Lieu de l'événement présentiel (adresse complète).
     *
     * Utilisé uniquement pour eventMode = PRESENTIEL.
     * Exemple : "12 rue de la Roquette, 75011 Paris"
     *
     * nullable: true — ignoré pour les événements VISIO et les formations CONTENU.
     * length: 255 = cohérent avec les autres champs adresse du projet.
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $eventLocation = null;

    /**
     * URL du lien de connexion pour un événement en visio (Zoom, Google Meet, Jitsi…).
     *
     * Utilisé uniquement pour eventMode = VISIO.
     * Exemple : "https://us02web.zoom.us/j/85012345678?pwd=XXX"
     *
     * nullable: true — ignoré pour les événements PRESENTIEL et les formations CONTENU.
     * length: 500 — les URL Zoom avec mot de passe peuvent être longues (cohérent
     *   avec trailerVideoUrl qui utilise aussi 500 pour les URL Bunny Stream signées).
     *
     * IMPORTANT : contrairement à trailerVideoUrl, ce champ n'est PAS soumis à la
     * liste blanche isAllowedVideoUrl() car ce n'est pas une iframe vidéo — c'est
     * un lien de redirection externe. La validation se limite à vérifier que l'URL
     * est syntaxiquement valide (filter_var FILTER_VALIDATE_URL).
     */
    #[ORM\Column(type: 'string', length: 500, nullable: true)]
    private ?string $eventExternalUrl = null;

    /**
     * Nombre de places disponibles pour cet événement.
     *
     * null  → illimité (comportement par défaut pour les formations CONTENU).
     * int   → nombre de places max (utile pour les événements avec inscription).
     *
     * En phase 1, la capacité est informative. En phase 2, le service
     * d'inscription vérifiera que les places ne sont pas épuisées avant
     * d'autoriser une nouvelle inscription.
     *
     * Voir getSeatsRemaining() pour calculer les places restantes.
     */
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $capacity = null;

    // ─── Publication ──────────────────────────────────────────────────────────

    /**
     * La formation est-elle visible publiquement ?
     * false → brouillon (admin seulement) ou formation retirée du site
     *         (admin et membres déjà inscrits, cf. CourseService::unpublish())
     * true  → publiée, visible dans le catalogue et accessible aux inscrits
     *
     * La publication se fait via CourseService::publish() qui valide les prérequis
     * (au moins un module avec une leçon) avant de passer is_published à true.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $isPublished = false;

    /**
     * Horodatage de la première publication.
     * null tant que la formation n'a jamais été publiée.
     * Reste figé même si la formation est dépubliée puis republiée.
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $publishedAt = null;

    // ─── Timestamps ───────────────────────────────────────────────────────────

    /**
     * Date/heure de création de l'enregistrement.
     * Initialisée par #[ORM\PrePersist] — ne change jamais ensuite.
     */
    #[ORM\Column(type: 'datetime', nullable: false)]
    private \DateTimeInterface $createdAt;

    /**
     * Date/heure de la dernière modification.
     * Initialisée au moment de la création, mise à jour à chaque modification.
     * nullable: true → compat avec des lignes éventuellement importées sans updatedAt.
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $updatedAt = null;

    // ─── Relations ────────────────────────────────────────────────────────────

    /**
     * Modules composant cette formation, dans l'ordre défini par orderPosition.
     *
     * cascade: ['persist', 'remove'] :
     *   - persist → sauvegarder un Course sauvegarde aussi ses modules attachés
     *   - remove  → supprimer un Course supprime aussi ses modules (et par cascade
     *               leurs leçons, via orphanRemoval de CourseModule)
     *
     * orphanRemoval: true → si un module est retiré de cette collection
     * (ex : $course->getModules()->removeElement($module)), Doctrine le
     * supprime physiquement en base lors du flush(). Évite les "orphelins".
     *
     * @var Collection<int, CourseModule>
     */
    #[ORM\OneToMany(
        mappedBy: 'course',
        targetEntity: CourseModule::class,
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    #[ORM\OrderBy(['orderPosition' => 'ASC'])]
    private Collection $modules;

    /**
     * Inscriptions des apprenants à cette formation.
     *
     * orphanRemoval: true → supprimer une inscription de la collection
     * la supprime aussi en base (utile pour le désabonnement).
     *
     * @var Collection<int, CourseEnrollment>
     */
    #[ORM\OneToMany(
        mappedBy: 'course',
        targetEntity: CourseEnrollment::class,
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    private Collection $enrollments;

    // ─── Constructeur ─────────────────────────────────────────────────────────

    public function __construct()
    {
        // Initialiser les collections évite les null check partout dans le code
        $this->modules     = new ArrayCollection();
        $this->enrollments = new ArrayCollection();
    }

    // ─── Callbacks de cycle de vie ────────────────────────────────────────────

    /**
     * Appelé automatiquement par Doctrine juste avant l'INSERT initial.
     * On initialise les deux timestamps au même instant.
     */
    #[ORM\PrePersist]
    public function initTimestamps(): void
    {
        $now = new \DateTime();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * Appelé automatiquement par Doctrine juste avant chaque UPDATE.
     * Met à jour updatedAt pour refléter la date de la dernière modification.
     */
    #[ORM\PreUpdate]
    public function updateTimestamp(): void
    {
        $this->updatedAt = new \DateTime();
    }

    // ─── Getters / Setters ────────────────────────────────────────────────────

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;
        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;
        return $this;
    }

    public function getSubtitle(): ?string
    {
        return $this->subtitle;
    }

    public function setSubtitle(?string $subtitle): static
    {
        $this->subtitle = $subtitle;
        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;
        return $this;
    }

    public function getCoverImage(): ?string
    {
        return $this->coverImage;
    }

    public function setCoverImage(?string $coverImage): static
    {
        $this->coverImage = $coverImage;
        return $this;
    }

    public function getTrailerVideoUrl(): ?string
    {
        return $this->trailerVideoUrl;
    }

    public function setTrailerVideoUrl(?string $trailerVideoUrl): static
    {
        $this->trailerVideoUrl = $trailerVideoUrl;
        return $this;
    }

    public function getInstructorName(): ?string
    {
        return $this->instructorName;
    }

    public function setInstructorName(?string $instructorName): static
    {
        $this->instructorName = $instructorName;
        return $this;
    }

    public function getInstructorBio(): ?string
    {
        return $this->instructorBio;
    }

    public function setInstructorBio(?string $instructorBio): static
    {
        $this->instructorBio = $instructorBio;
        return $this;
    }

    public function getInstructorAvatar(): ?string
    {
        return $this->instructorAvatar;
    }

    public function setInstructorAvatar(?string $instructorAvatar): static
    {
        $this->instructorAvatar = $instructorAvatar;
        return $this;
    }

    public function getDurationMinutesTotal(): ?int
    {
        return $this->durationMinutesTotal;
    }

    public function setDurationMinutesTotal(?int $durationMinutesTotal): static
    {
        $this->durationMinutesTotal = $durationMinutesTotal;
        return $this;
    }

    public function getLevel(): CourseLevel
    {
        return $this->level;
    }

    public function setLevel(CourseLevel $level): static
    {
        $this->level = $level;
        return $this;
    }

    public function isPublished(): bool
    {
        return $this->isPublished;
    }

    public function setIsPublished(bool $isPublished): static
    {
        $this->isPublished = $isPublished;
        return $this;
    }

    public function getPublishedAt(): ?\DateTimeInterface
    {
        return $this->publishedAt;
    }

    public function setPublishedAt(?\DateTimeInterface $publishedAt): static
    {
        $this->publishedAt = $publishedAt;
        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeInterface
    {
        return $this->updatedAt;
    }

    // ─── Méthodes de collection : modules ─────────────────────────────────────

    /**
     * @return Collection<int, CourseModule>
     */
    public function getModules(): Collection
    {
        return $this->modules;
    }

    /**
     * Ajoute un module à la formation et synchronise la relation inverse
     * (CourseModule.$course) pour que les deux côtés restent cohérents.
     */
    public function addModule(CourseModule $module): static
    {
        if (!$this->modules->contains($module)) {
            $this->modules->add($module);
            $module->setCourse($this);
        }
        return $this;
    }

    /**
     * Retire un module de la collection.
     * Grâce à orphanRemoval: true, Doctrine le supprimera en base au prochain flush().
     */
    public function removeModule(CourseModule $module): static
    {
        $this->modules->removeElement($module);
        return $this;
    }

    // ─── Méthodes de collection : enrollments ─────────────────────────────────

    /**
     * @return Collection<int, CourseEnrollment>
     */
    public function getEnrollments(): Collection
    {
        return $this->enrollments;
    }

    /**
     * Crée l'association entre un apprenant et cette formation.
     * En pratique, l'inscription se fait via CourseEnrollmentService pour
     * vérifier les doublons et envoyer l'email de confirmation.
     */
    public function addEnrollment(CourseEnrollment $enrollment): static
    {
        if (!$this->enrollments->contains($enrollment)) {
            $this->enrollments->add($enrollment);
            $enrollment->setCourse($this);
        }
        return $this;
    }

    /**
     * Retire une inscription de la collection.
     * orphanRemoval: true → la ligne sera supprimée en base au flush().
     */
    public function removeEnrollment(CourseEnrollment $enrollment): static
    {
        $this->enrollments->removeElement($enrollment);
        return $this;
    }

    // ─── Getters / Setters — Tarification Stripe ──────────────────────────────

    /**
     * Retourne le prix en centimes, ou null si la formation est gratuite / sans prix.
     */
    public function getPriceInCents(): ?int
    {
        return $this->priceInCents;
    }

    /**
     * Définit le prix en centimes.
     * Exemple : setPriceInCents(2900) pour un prix de 29,00€.
     *
     * Passer null pour marquer la formation comme gratuite / sans tarif défini.
     * Attention : modifier ce champ nécessite de recréer le Price Stripe via
     * StripeService::createOrUpdateCourseProduct() (le Price Stripe est immuable).
     */
    public function setPriceInCents(?int $priceInCents): static
    {
        $this->priceInCents = $priceInCents;
        return $this;
    }

    /**
     * Retourne le prix formaté en euros pour l'affichage (ex : "29,00 €").
     *
     * Retourne "Gratuit" si le prix est null ou égal à 0.
     * Utilisé dans les templates Twig et les emails de confirmation.
     *
     * Exemples :
     *   2900  → "29,00 €"
     *   990   → "9,90 €"
     *   null  → "Gratuit"
     *   0     → "Gratuit"
     */
    public function getFormattedPrice(): string
    {
        if ($this->priceInCents === null || $this->priceInCents === 0) {
            return 'Gratuit';
        }

        // number_format(float, décimales, séparateur_décimal, séparateur_milliers)
        // On divise par 100 pour repasser en euros, avec 2 décimales et une virgule.
        return number_format($this->priceInCents / 100, 2, ',', ' ') . ' €';
    }

    /**
     * Retourne l'ID du produit Stripe associé à cette formation, ou null.
     */
    public function getStripeProductId(): ?string
    {
        return $this->stripeProductId;
    }

    /**
     * Enregistre l'ID du produit Stripe.
     * Appelé par StripeService::createOrUpdateCourseProduct() uniquement.
     */
    public function setStripeProductId(?string $stripeProductId): static
    {
        $this->stripeProductId = $stripeProductId;
        return $this;
    }

    /**
     * Retourne l'ID du prix Stripe actif pour cette formation, ou null.
     */
    public function getStripePriceId(): ?string
    {
        return $this->stripePriceId;
    }

    /**
     * Enregistre l'ID du prix Stripe.
     * Appelé par StripeService::createOrUpdateCourseProduct() uniquement.
     * Remplace l'ancien Price si le prix a changé.
     */
    public function setStripePriceId(?string $stripePriceId): static
    {
        $this->stripePriceId = $stripePriceId;
        return $this;
    }

    // ─── Getters / Setters — Type et champs événement ─────────────────────────

    /**
     * Retourne le type de la formation : CONTENU ou EVENEMENT.
     */
    public function getType(): CourseType
    {
        return $this->type;
    }

    /**
     * Définit le type de la formation.
     * Changer le type d'une formation existante publiée est déconseillé —
     * l'admin doit dépublier d'abord pour s'assurer de la cohérence des données.
     */
    public function setType(CourseType $type): static
    {
        $this->type = $type;
        return $this;
    }

    /**
     * Retourne le mode de l'événement (VISIO ou PRESENTIEL), ou null si non applicable.
     */
    public function getEventMode(): ?CourseEventMode
    {
        return $this->eventMode;
    }

    /**
     * Définit le mode de l'événement.
     * null = non renseigné (formation CONTENU ou événement en cours de saisie).
     */
    public function setEventMode(?CourseEventMode $eventMode): static
    {
        $this->eventMode = $eventMode;
        return $this;
    }

    /**
     * Retourne la date et heure de début de l'événement, ou null.
     */
    public function getEventStartAt(): ?\DateTimeInterface
    {
        return $this->eventStartAt;
    }

    /**
     * Définit la date et heure de début de l'événement.
     */
    public function setEventStartAt(?\DateTimeInterface $eventStartAt): static
    {
        $this->eventStartAt = $eventStartAt;
        return $this;
    }

    /**
     * Retourne la date et heure de fin de l'événement, ou null.
     */
    public function getEventEndAt(): ?\DateTimeInterface
    {
        return $this->eventEndAt;
    }

    /**
     * Définit la date et heure de fin de l'événement.
     */
    public function setEventEndAt(?\DateTimeInterface $eventEndAt): static
    {
        $this->eventEndAt = $eventEndAt;
        return $this;
    }

    /**
     * Retourne l'adresse du lieu de l'événement présentiel, ou null.
     */
    public function getEventLocation(): ?string
    {
        return $this->eventLocation;
    }

    /**
     * Définit l'adresse du lieu de l'événement présentiel.
     */
    public function setEventLocation(?string $eventLocation): static
    {
        $this->eventLocation = $eventLocation;
        return $this;
    }

    /**
     * Retourne le lien de connexion de l'événement visio, ou null.
     */
    public function getEventExternalUrl(): ?string
    {
        return $this->eventExternalUrl;
    }

    /**
     * Définit le lien de connexion de l'événement visio.
     */
    public function setEventExternalUrl(?string $eventExternalUrl): static
    {
        $this->eventExternalUrl = $eventExternalUrl;
        return $this;
    }

    /**
     * Retourne la capacité maximale de l'événement (nombre de places), ou null si illimité.
     */
    public function getCapacity(): ?int
    {
        return $this->capacity;
    }

    /**
     * Définit la capacité maximale de l'événement.
     * null = illimité.
     */
    public function setCapacity(?int $capacity): static
    {
        $this->capacity = $capacity;
        return $this;
    }

    // ─── Méthodes utilitaires — type événement ────────────────────────────────

    /**
     * Retourne true si cette formation est un événement (visio ou présentiel).
     *
     * Méthode utilitaire pour éviter la comparaison de l'enum dans les templates
     * et les contrôleurs :
     *
     *   // Préférer :
     *   $course->isEvent()
     *   // Plutôt que :
     *   $course->getType() === CourseType::EVENEMENT
     *
     * Utilisation Twig : {% if course.isEvent() %}
     */
    public function isEvent(): bool
    {
        return $this->type === CourseType::EVENEMENT;
    }

    /**
     * Calcule et retourne le nombre de places restantes pour cet événement.
     *
     * Retourne null si :
     *   - la capacité n'est pas définie (illimité)
     *   - la formation n'est pas un événement
     *
     * Retourne 0 si toutes les places sont prises (enrollment count >= capacity).
     *
     * Note phase 1 :
     *   Cette méthode est implémentée de manière simple ici pour éviter
     *   une requête SQL supplémentaire — elle se base sur la collection
     *   en mémoire (enrollments déjà chargés par Doctrine).
     *   Si les enrollments ne sont pas chargés (lazy loading), Doctrine
     *   déclenchera automatiquement un SELECT COUNT.
     *   En phase 2, on créera une requête COUNT dédiée dans CourseRepository
     *   pour éviter le chargement complet de la collection.
     */
    public function getSeatsRemaining(): ?int
    {
        // Pas de capacité définie → illimité → null
        if ($this->capacity === null) {
            return null;
        }

        // Nombre d'inscriptions actuelles (peut déclencher un lazy load)
        $enrolledCount = $this->enrollments->count();

        // max(0, ...) pour éviter les valeurs négatives si des données
        // incohérentes existent en base (ex : suppression manuelle d'enrollments)
        return max(0, $this->capacity - $enrolledCount);
    }
}
