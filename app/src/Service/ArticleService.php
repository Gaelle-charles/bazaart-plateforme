<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\DisciplineRepository;
use App\Repository\ArtistProfileRepository;
use App\Entity\Discipline;
use App\Entity\ArtistProfile;
use App\Entity\Article;
use App\Entity\User;
use App\Enum\ArticleRubrique;
use App\Enum\ArticleStatus;
use App\Repository\ArticleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Logique métier pour les articles.
 * Gère la création, la mise à jour, la génération de slug et l'upload de couverture.
 *
 * Décision produit V1 : la publication, modification et suppression d'articles
 * est réservée exclusivement aux ROLE_ADMIN.
 * L'AuthorizationCheckerInterface est injectée pour utiliser la hiérarchie de rôles
 * Symfony (contrairement à getRoles() qui ne voit que les rôles stockés en base,
 * sans tenir compte de la hiérarchie définie dans security.yaml).
 */
class ArticleService
{
    private const COVER_DIR = 'uploads/articles';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ArticleRepository $articleRepository,
        private readonly string $projectDir,
        // Injectée pour les vérifications d'autorisation respectant la hiérarchie de rôles Symfony.
        // Préféré à $user->getRoles() + in_array() qui ignore la hiérarchie (security.yaml).
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        // Référentiels utilisés pour rattacher un article à une discipline / un artiste
        // et pour proposer les filtres du média.
        private readonly DisciplineRepository $disciplineRepository,
        private readonly ArtistProfileRepository $artistProfileRepository,
    ) {}

    /**
     * Prépare la liste des articles du média et ses filtres.
     *
     * Appelé par l'index général et par la page d'une rubrique. Les filtres
     * arrivent de l'URL (?discipline=3&artiste=12&date=2026-12) : ils sont
     * nettoyés ICI, jamais dans le contrôleur ni dans le gabarit. Une valeur
     * invalide est ignorée (pas d'erreur : la liste s'affiche sans ce filtre).
     *
     * Les choix proposés (disciplines, artistes, mois) sont calculés à partir
     * des articles publiés de la rubrique : on ne propose jamais un filtre qui
     * donnerait une liste vide dès le premier clic.
     *
     * @param array<string, mixed> $query Paramètres de l'URL
     *
     * @return array{
     *     articles: Article[],
     *     filters: array{discipline: ?int, artiste: ?int, date: ?string},
     *     disciplines: Discipline[],
     *     artists: ArtistProfile[],
     *     months: list<\DateTimeImmutable>,
     *     spotlight: ?array{taDose: ?Article, portrait: ?Article, agenda: Article[], photos: Article[]}
     * }
     */
    public function buildListing(?ArticleRubrique $rubrique, array $query): array
    {
        $disciplineId = isset($query['discipline']) && ctype_digit((string) $query['discipline']) ? (int) $query['discipline'] : null;
        $artistId     = isset($query['artiste']) && ctype_digit((string) $query['artiste']) ? (int) $query['artiste'] : null;

        // Date attendue au format AAAA-MM (ex. 2026-12). Le « ! » remet le jour
        // et l'heure à zéro ; on vérifie aussi qu'on retombe sur la même valeur
        // (createFromFormat accepte « 2026-13 » en le transformant en janvier).
        $month   = null;
        $rawDate = is_string($query['date'] ?? null) ? $query['date'] : '';
        if ($rawDate !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m', $rawDate);
            if ($parsed !== false && $parsed->format('Y-m') === $rawDate) {
                $month = $parsed;
            }
        }

        // Tous les articles de la rubrique, SANS filtre : sert à construire les choix.
        $all = $this->articleRepository->findPublished($rubrique);

        $disciplines = [];
        $artists     = [];
        $months      = [];
        foreach ($all as $article) {
            if ($article->getDiscipline() !== null) {
                $disciplines[$article->getDiscipline()->getId()] = $article->getDiscipline();
            }
            // Le filtre « par artiste » affiche le nom de scène : on n'y propose
            // pas le profil d'un compte anonymisé (RGPD), qui ne doit plus apparaître.
            if ($article->getFeaturedArtist() !== null && $article->getFeaturedArtist()->isPubliclyVisible()) {
                $artists[$article->getFeaturedArtist()->getId()] = $article->getFeaturedArtist();
            }
            if ($article->getPublishedAt() !== null) {
                $key = $article->getPublishedAt()->format('Y-m');
                $months[$key] ??= new \DateTimeImmutable($key . '-01');
            }
        }
        usort($disciplines, static fn (Discipline $a, Discipline $b): int => strcmp($a->getName(), $b->getName()));
        usort($artists, static fn (ArtistProfile $a, ArtistProfile $b): int => strcmp($a->getDisplayName(), $b->getDisplayName()));
        krsort($months); // du mois le plus récent au plus ancien

        $hasFilter = $disciplineId !== null || $artistId !== null || $month !== null;

        return [
            'articles'    => $hasFilter ? $this->articleRepository->findPublished($rubrique, $disciplineId, $artistId, $month) : $all,
            'filters'     => ['discipline' => $disciplineId, 'artiste' => $artistId, 'date' => $month?->format('Y-m')],
            'disciplines' => $disciplines,
            'artists'     => $artists,
            'months'      => array_values($months),
            // La « une » en bento n'existe que sur l'accueil du média, sans filtre :
            // dès qu'on filtre ou qu'on entre dans une rubrique, on veut la liste seule.
            'spotlight'   => ($rubrique === null && !$hasFilter) ? $this->buildSpotlight($all) : null,
        ];
    }

    /**
     * Compose la « une » de l'accueil du média (maquette média, annexe A) :
     * la dernière « Ta dose », le dernier portrait, les trois derniers contenus
     * de l'agenda et deux photos de couverture.
     *
     * Pourquoi ici et pas dans le gabarit : choisir QUELS articles montrer est
     * une règle éditoriale (logique métier). Twig ne fait qu'afficher.
     * Pourquoi sans nouvelle requête : la liste $articles est déjà chargée et
     * triée du plus récent au plus ancien ; on la parcourt une seule fois.
     *
     * @param Article[] $articles Articles publiés, du plus récent au plus ancien
     *
     * @return array{taDose: ?Article, portrait: ?Article, agenda: Article[], photos: Article[]}
     */
    private function buildSpotlight(array $articles): array
    {
        $spotlight = ['taDose' => null, 'portrait' => null, 'agenda' => [], 'photos' => []];

        foreach ($articles as $article) {
            $rubrique = $article->getRubrique();

            // ??= : on ne garde que le PREMIER rencontré, donc le plus récent.
            if ($rubrique === ArticleRubrique::TaDose) {
                $spotlight['taDose'] ??= $article;
            } elseif ($rubrique === ArticleRubrique::Portraits) {
                $spotlight['portrait'] ??= $article;
            } elseif ($rubrique === ArticleRubrique::Agenda && count($spotlight['agenda']) < 3) {
                $spotlight['agenda'][] = $article;
            }

            // Deux photos pour le bento : les deux articles les plus récents
            // qui ont une image de couverture (jamais d'image inventée).
            if ($article->getCoverImagePath() !== null && count($spotlight['photos']) < 2) {
                $spotlight['photos'][] = $article;
            }
        }

        return $spotlight;
    }

    /**
     * Listes proposées dans le formulaire d'article (rubrique, discipline, artiste).
     *
     * Les artistes viennent de findAllOrderedByName(), et non de l'annuaire
     * (findAllForDirectory()) : depuis ADR-0046, l'annuaire écarte les comptes qui
     * n'ont plus ROLE_ARTIST (structures validées) et les comptes anonymisés. Un
     * article déjà publié doit garder son artiste dans la liste, même si ce compte
     * est devenu une structure. Les comptes supprimés restent écartés (RGPD) : on ne
     * peut pas consacrer un nouvel article à leur profil.
     *
     * @return array{rubriques: list<ArticleRubrique>, disciplines: Discipline[], artists: ArtistProfile[]}
     */
    public function getFormChoices(): array
    {
        return [
            'rubriques'   => ArticleRubrique::ordered(),
            'disciplines' => $this->disciplineRepository->findAllOrdered(),
            'artists'     => $this->artistProfileRepository->findAllOrderedByName(),
        ];
    }

    /**
     * Crée ou met à jour un article.
     * Retourne l'article sauvegardé, ou un message d'erreur.
     *
     * @param Article|null $article Null pour créer, article existant pour modifier
     */
    public function saveArticle(
        User $author,
        array $data,
        ?UploadedFile $coverFile,
        ?Article $article = null,
    ): Article|string {
        // --- Validation ---
        $title   = trim($data['title'] ?? '');
        $content = trim($data['content'] ?? '');

        if ($title === '') {
            return 'Le titre est obligatoire.';
        }
        if (mb_strlen($title) > 255) {
            return 'Le titre ne peut pas dépasser 255 caractères.';
        }
        if ($content === '') {
            return 'Le contenu est obligatoire.';
        }

        // --- Création ou récupération de l'entité ---
        $isNew = ($article === null);
        if ($isNew) {
            $article = new Article();
            $article->setAuthor($author);
        }

        $article->setTitle($title);
        $article->setContent($content);
        $article->setExcerpt(trim($data['excerpt'] ?? '') ?: null);

        // --- Rubrique ---
        // tryFrom() renvoie null si la valeur reçue n'est pas une rubrique connue
        // (champ laissé vide, ou valeur bricolée dans le formulaire) : l'article
        // est alors enregistré sans rubrique, jamais avec une valeur invalide.
        $rubriqueValue = $data['rubrique'] ?? '';
        $article->setRubrique(is_string($rubriqueValue) ? ArticleRubrique::tryFrom($rubriqueValue) : null);

        // --- Discipline et artiste présenté (facultatifs) ---
        // Le formulaire envoie un identifiant ou une chaîne vide. find() renvoie
        // null si l'identifiant n'existe pas : l'article est alors simplement
        // enregistré sans discipline / sans artiste.
        $disciplineId = (int) ($data['discipline'] ?? 0);
        $article->setDiscipline($disciplineId > 0 ? $this->disciplineRepository->find($disciplineId) : null);

        $artistId = (int) ($data['featured_artist'] ?? 0);
        $article->setFeaturedArtist($artistId > 0 ? $this->artistProfileRepository->find($artistId) : null);

        // --- Génération du slug ---
        // On génère le slug uniquement à la création (évite de casser les URLs existantes)
        if ($isNew) {
            $article->setSlug($this->generateUniqueSlug($title));
        }

        // --- Gestion du statut ---
        // Le bouton cliqué ('save_draft' ou 'save_publish') détermine le statut
        $action = $data['action'] ?? 'save_draft';
        if ($action === 'save_publish') {
            if ($article->isDraft()) {
                // On enregistre la date de première publication
                $article->setPublishedAt(new \DateTime());
            }
            $article->setStatus(ArticleStatus::Published);
        } else {
            $article->setStatus(ArticleStatus::Draft);
        }

        // --- Upload de l'image de couverture ---
        if ($coverFile !== null) {
            // Supprime l'ancienne image si elle existe
            $this->deleteCover($article->getCoverImagePath());
            $filename = uniqid('cover_') . '.' . $coverFile->guessExtension();
            $coverFile->move($this->projectDir . '/public/' . self::COVER_DIR, $filename);
            $article->setCoverImagePath(self::COVER_DIR . '/' . $filename);
        }

        $this->em->persist($article);
        $this->em->flush();

        return $article;
    }

    /**
     * Supprime un article.
     *
     * Décision produit V1 : seuls les ROLE_ADMIN peuvent supprimer des articles.
     * La clause « auteur » a été retirée car :
     *   - elle constituait une bombe à retardement si un futur appelant contournait
     *     le contrôleur (un artiste auteur d'un vieil article aurait pu supprimer) ;
     *   - in_array('ROLE_ADMIN', $user->getRoles()) ignorait la hiérarchie Symfony.
     *
     * On utilise AuthorizationCheckerInterface::isGranted() pour respecter la
     * hiérarchie de rôles définie dans security.yaml (ROLE_ADMIN hérite de tout).
     *
     * Le paramètre $user est conservé dans la signature pour ne pas casser l'appelant
     * existant (ArticleController::delete) — il n'est plus utilisé en interne.
     * Un refactor de la signature pourra être fait en V2 si le contrôleur est mis à jour.
     */
    public function deleteArticle(Article $article, User $user): bool
    {
        // Seul un admin peut supprimer un article — vérification via la hiérarchie Symfony.
        if (!$this->authorizationChecker->isGranted('ROLE_ADMIN')) {
            return false;
        }

        $this->deleteCover($article->getCoverImagePath());
        $this->em->remove($article);
        $this->em->flush();

        return true;
    }

    /**
     * Génère un slug unique à partir d'un titre.
     * Ex: "Mon Premier Article !" → "mon-premier-article"
     * Si le slug existe déjà en base, ajoute un suffixe numérique.
     */
    private function generateUniqueSlug(string $title): string
    {
        // Translittération des caractères accentués
        $slug = $title;
        $slug = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $slug) ?: $slug;

        // Minuscules, remplace les non-alphanumériques par des tirets
        $slug = strtolower($slug);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        $slug = trim($slug, '-');

        // Vérifie l'unicité et ajoute un suffixe si nécessaire (-2, -3, ...)
        $baseSlug = $slug;
        $counter  = 1;
        while ($this->articleRepository->findOneBy(['slug' => $slug]) !== null) {
            $counter++;
            $slug = $baseSlug . '-' . $counter;
        }

        return $slug;
    }

    /**
     * Supprime le fichier image de couverture du disque.
     */
    private function deleteCover(?string $coverPath): void
    {
        if ($coverPath === null) {
            return;
        }
        $fullPath = $this->projectDir . '/public/' . $coverPath;
        if (file_exists($fullPath)) {
            unlink($fullPath);
        }
    }
}
