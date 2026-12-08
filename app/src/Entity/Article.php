<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ArticleRubrique;
use App\Enum\ArticleStatus;
use App\Repository\ArticleRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Article représente un article de blog/magazine long format.
 * Contrairement aux Posts (courts, communautaires), les articles sont
 * structurés : titre, accroche, contenu long, image de couverture.
 *
 * Cycle de vie : Draft (brouillon) → Published (publié), cf. ArticleStatus.
 */
#[ORM\Entity(repositoryClass: ArticleRepository::class)]
#[ORM\Table(name: 'articles')]
#[ORM\Index(name: 'idx_articles_rubrique', columns: ['rubrique'])]
#[ORM\HasLifecycleCallbacks]
class Article
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    /**
     * Titre de l'article — affiché en gros sur la page et dans les listes.
     */
    #[ORM\Column(type: 'string', length: 255)]
    private string $title;

    /**
     * Slug : version "URL-friendly" du titre.
     * Ex: "Mon premier article" → "mon-premier-article"
     * Utilisé dans l'URL : /articles/mon-premier-article
     * Doit être unique en base.
     */
    #[ORM\Column(type: 'string', length: 255, unique: true)]
    private string $slug;

    /**
     * Accroche courte affichée dans les listes (max ~300 caractères).
     * Résume l'article pour donner envie de lire.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $excerpt = null;

    /**
     * Contenu complet de l'article en texte libre.
     * Affiché avec nl2br (retours à la ligne respectés).
     */
    #[ORM\Column(type: 'text')]
    private string $content;

    /**
     * Chemin relatif vers l'image de couverture.
     * Ex: "uploads/articles/cover_abc123.jpg"
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $coverImagePath = null;

    /**
     * Auteur de l'article (l'utilisateur connecté au moment de la création).
     */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $author;

    /**
     * Statut de publication — voir App\Enum\ArticleStatus.
     *
     * Pourquoi `enumType: ArticleStatus::class` ?
     * Doctrine sait stocker un enum en BDD comme sa valeur backed (ici un string).
     * En PHP la propriété est typée `ArticleStatus`, donc le moteur PHP refuse
     * toute autre valeur. Côté SQL, la colonne reste un VARCHAR(20) classique :
     * pas de migration nécessaire, les valeurs 'draft'/'published' existantes
     * sont automatiquement hydratées en cases de l'enum.
     */
    #[ORM\Column(type: 'string', length: 20, enumType: ArticleStatus::class)]
    private ArticleStatus $status = ArticleStatus::Draft;

    /**
     * Rubrique du média (Ta dose, Portraits, Agenda…). Elle donne sa couleur à
     * l'en-tête de l'article et permet de filtrer l'index.
     *
     * Nullable : les articles écrits AVANT l'arrivée des rubriques n'en ont pas.
     * Ils restent visibles dans l'index général, sans rubrique.
     * En base : VARCHAR(20) contenant la valeur de l'enum (ex. 'ta-dose').
     */
    #[ORM\Column(type: 'string', length: 20, nullable: true, enumType: ArticleRubrique::class)]
    private ?ArticleRubrique $rubrique = null;

    /**
     * Discipline artistique dont parle l'article (arts visuels, musique, danse…).
     * Sert au filtre « par discipline » du média. Facultative.
     * onDelete SET NULL : si une discipline est supprimée du référentiel,
     * l'article est conservé, simplement sans discipline.
     */
    #[ORM\ManyToOne(targetEntity: Discipline::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Discipline $discipline = null;

    /**
     * Artiste de la plateforme à qui l'article est consacré (portrait, interview…).
     * À ne pas confondre avec $author, qui est la personne qui ÉCRIT l'article.
     * Sert au filtre « par artiste » et à la fiche artiste affichée à côté du
     * texte, avec le lien « Voir sur BazaArt ». Facultatif.
     * onDelete SET NULL : si le profil est supprimé (RGPD), l'article reste.
     */
    #[ORM\ManyToOne(targetEntity: ArtistProfile::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ArtistProfile $featuredArtist = null;

    /**
     * Date de publication effective (quand le statut passe à 'published').
     * Null si l'article est encore en brouillon.
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $publishedAt = null;

    #[ORM\Column(type: 'datetime')]
    private \DateTimeInterface $createdAt;

    #[ORM\Column(type: 'datetime')]
    private \DateTimeInterface $updatedAt;

    #[ORM\PrePersist]
    public function initTimestamps(): void
    {
        $this->createdAt = new \DateTime();
        $this->updatedAt = new \DateTime();
    }

    #[ORM\PreUpdate]
    public function updateTimestamp(): void
    {
        $this->updatedAt = new \DateTime();
    }

    // --- Getters / Setters ---

    public function getDiscipline(): ?Discipline
    {
        return $this->discipline;
    }

    public function setDiscipline(?Discipline $discipline): static
    {
        $this->discipline = $discipline;

        return $this;
    }

    public function getFeaturedArtist(): ?ArtistProfile
    {
        return $this->featuredArtist;
    }

    public function setFeaturedArtist(?ArtistProfile $featuredArtist): static
    {
        $this->featuredArtist = $featuredArtist;

        return $this;
    }

    public function getRubrique(): ?ArticleRubrique
    {
        return $this->rubrique;
    }

    public function setRubrique(?ArticleRubrique $rubrique): static
    {
        $this->rubrique = $rubrique;

        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;
        return $this;
    }

    public function getExcerpt(): ?string
    {
        return $this->excerpt;
    }

    public function setExcerpt(?string $excerpt): static
    {
        $this->excerpt = $excerpt;
        return $this;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function setContent(string $content): static
    {
        $this->content = $content;
        return $this;
    }

    public function getCoverImagePath(): ?string
    {
        return $this->coverImagePath;
    }

    public function setCoverImagePath(?string $coverImagePath): static
    {
        $this->coverImagePath = $coverImagePath;
        return $this;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function setAuthor(User $author): static
    {
        $this->author = $author;
        return $this;
    }

    public function getStatus(): ArticleStatus
    {
        return $this->status;
    }

    public function setStatus(ArticleStatus $status): static
    {
        $this->status = $status;
        return $this;
    }

    public function isPublished(): bool
    {
        // Comparaison d'enum par identité (===) : deux cases du même enum
        // sont identiques uniquement si elles pointent sur la même case.
        return $this->status === ArticleStatus::Published;
    }

    public function isDraft(): bool
    {
        return $this->status === ArticleStatus::Draft;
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

    public function getUpdatedAt(): \DateTimeInterface
    {
        return $this->updatedAt;
    }
}
