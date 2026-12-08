<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ForumCategory;
use App\Entity\ForumThread;
use App\Enum\ForumThreadSort;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repository pour les threads du forum.
 *
 * Centralise toutes les requêtes liées aux threads.
 * Le controller et le service délèguent ici toute la logique de persistance.
 *
 * @extends ServiceEntityRepository<ForumThread>
 */
class ForumThreadRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ForumThread::class);
    }

    /**
     * Retourne les threads d'une catégorie avec pagination.
     *
     * Tri appliqué (dans cet ordre de priorité) :
     *   1. isPinned DESC     → les threads épinglés sont toujours en tête
     *   2. NULLS LAST manuel → les threads sans réponse (lastReplyAt = NULL) passent EN FIN de liste
     *   3. lastReplyAt DESC  → les threads avec activité récente remontent
     *   4. createdAt DESC    → à égalité, les plus récents d'abord
     *
     * Correction 2 — Bug PostgreSQL NULLS FIRST :
     *   `ORDER BY last_reply_at DESC` génère implicitement NULLS FIRST en PostgreSQL.
     *   Conséquence : les threads sans aucune réponse (lastReplyAt = NULL) remontaient
     *   en tête de liste, devant les threads actifs — comportement inverse du voulu.
     *
     *   Solution : on ajoute une expression CASE WHEN intermédiaire qui vaut 0 quand
     *   lastReplyAt est renseigné, et 1 quand il est NULL. En triant ASC sur cette
     *   colonne calculée, les threads avec activité (0) passent avant les threads sans (1).
     *   Doctrine ORM 3.x supporte les expressions CASE WHEN dans addOrderBy().
     *
     * Les jointures FETCH évitent le problème N+1 lors de l'affichage de la liste
     * (accès à $thread->getAuthor()->getEmail() sans requête supplémentaire).
     *
     * @return ForumThread[]
     */
    public function findByCategory(ForumCategory $category, int $limit = 20, int $offset = 0): array
    {
        return $this->createQueryBuilder('t')
            // Charge l'auteur en même temps (évite N requêtes pour N threads)
            ->leftJoin('t.author', 'a')
            ->addSelect('a')
            // Charge la catégorie également (utile pour le breadcrumb dans les templates)
            ->leftJoin('t.category', 'c')
            ->addSelect('c')
            // Filtre : uniquement les threads de la catégorie demandée
            ->where('t.category = :category')
            ->setParameter('category', $category)
            // Tri 1 : threads épinglés toujours en premier
            ->orderBy('t.isPinned', 'DESC')
            // Tri 2 : simule NULLS LAST — 0 si lastReplyAt renseigné, 1 si NULL
            // Les threads avec activité (0) passent avant les threads sans réponse (1).
            ->addOrderBy('CASE WHEN t.lastReplyAt IS NULL THEN 1 ELSE 0 END', 'ASC')
            // Tri 3 : parmi les threads avec activité, le plus récent en premier
            ->addOrderBy('t.lastReplyAt', 'DESC')
            // Tri 4 : à égalité complète (ex : tous NULL), les plus récents en premier
            ->addOrderBy('t.createdAt', 'DESC')
            // Pagination
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getResult();
    }

    /**
     * Trouve un thread par son slug dans une catégorie donnée.
     *
     * La combinaison slug + catégorie est utilisée pour les URLs du type :
     * /forum/{categorySlug}/{threadSlug}
     *
     * On vérifie la catégorie en plus du slug pour éviter les collisions
     * entre threads de catégories différentes qui auraient le même slug.
     *
     * Retourne null si non trouvé (→ 404 dans le controller).
     */
    public function findBySlugAndCategory(string $slug, ForumCategory $category): ?ForumThread
    {
        return $this->createQueryBuilder('t')
            // Pré-charge l'auteur pour éviter une requête lazy lors de l'affichage
            ->leftJoin('t.author', 'a')
            ->addSelect('a')
            ->where('t.slug = :slug')
            ->andWhere('t.category = :category')
            ->setParameter('slug', $slug)
            ->setParameter('category', $category)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Compte le nombre total de threads dans une catégorie.
     *
     * Utilisé pour calculer le nombre de pages (pagination) et pour
     * afficher les statistiques de la catégorie (ex: "42 discussions").
     */
    public function countByCategory(ForumCategory $category): int
    {
        return (int) $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.category = :category')
            ->setParameter('category', $category)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Retourne les N threads les plus récents, toutes catégories confondues.
     *
     * Tri appliqué : updatedAt DESC — le thread avec la dernière activité
     * (nouveau post ou mise à jour) remonte en tête du feed.
     *
     * Pourquoi updatedAt et non lastReplyAt ?
     *   - updatedAt est toujours renseigné (jamais NULL), contrairement à lastReplyAt
     *     qui est NULL tant qu'il n'y a pas de réponse.
     *   - Utiliser updatedAt évite de reproduire le bug NULLS FIRST documenté
     *     dans findByCategory() et findLatestByCategory().
     *   - Un thread édité sans réponse remonte aussi, ce qui est souhaité ici.
     *
     * Jointures JOIN (pas LEFT JOIN) :
     *   On utilise INNER JOIN sur category et author car ces relations sont
     *   obligatoires (NOT NULL en base). Le JOIN est plus performant que
     *   LEFT JOIN et évite de charger des threads orphelins.
     *   Doctrine charge les entités jointes en même temps (FETCH JOIN via addSelect)
     *   ce qui évite les requêtes N+1 lors du rendu Twig :
     *     - thread.category.slug → pas de requête supplémentaire
     *     - thread.author.email  → pas de requête supplémentaire
     *
     * Utilisé par findForIndex() (tri « Récents », le tri par défaut de /forum).
     *
     * @return ForumThread[]
     */
    public function findRecent(int $limit = 20): array
    {
        return $this->createIndexQueryBuilder()
            // Tri unique : activité la plus récente en tête (updatedAt jamais NULL)
            ->orderBy('t.updatedAt', 'DESC')
            // Limite le nombre de résultats pour le feed de la page d'accueil
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Retourne les sujets de l'accueil du forum selon la pilule choisie :
     * RÉCENTS · POPULAIRES · SANS RÉPONSE (cf. enum ForumThreadSort).
     *
     * Pourquoi la requête est ici et pas dans le contrôleur ?
     *   Convention du projet : le contrôleur ne fait que lire l'URL et rendre le
     *   gabarit ; tout ce qui touche à la base (WHERE, ORDER BY) vit dans le
     *   repository. Le contrôleur passe un ForumThreadSort DÉJÀ validé : aucune
     *   chaîne venue de l'URL n'arrive jusqu'à la requête.
     *
     * Les trois cas :
     *   - RECENT     → findRecent() : activité récente d'abord (comportement d'origine).
     *   - POPULAR    → le plus de réponses d'abord. On trie sur `repliesCount`, le
     *                  compteur dénormalisé tenu à jour par ForumService : pas de
     *                  COUNT() ni de jointure sur les réponses. À égalité, le sujet
     *                  à l'activité la plus récente passe devant (ordre stable).
     *   - UNANSWERED → uniquement les sujets à 0 réponse (repliesCount = 0),
     *                  les plus récemment actifs d'abord.
     *
     * `match` est exhaustif : si un nouveau case est ajouté à l'enum sans être
     * traité ici, PHPStan (et PHP à l'exécution) le signalera.
     *
     * @return ForumThread[]
     */
    public function findForIndex(ForumThreadSort $sort, int $limit = 20): array
    {
        return match ($sort) {
            ForumThreadSort::RECENT => $this->findRecent($limit),

            ForumThreadSort::POPULAR => $this->createIndexQueryBuilder()
                ->orderBy('t.repliesCount', 'DESC')
                // Départage : à nombre de réponses égal, le plus récemment actif d'abord
                ->addOrderBy('t.updatedAt', 'DESC')
                ->setMaxResults($limit)
                ->getQuery()
                ->getResult(),

            ForumThreadSort::UNANSWERED => $this->createIndexQueryBuilder()
                // Filtre (et non tri) : on ne garde que les sujets sans réponse
                ->andWhere('t.repliesCount = 0')
                ->orderBy('t.updatedAt', 'DESC')
                ->setMaxResults($limit)
                ->getQuery()
                ->getResult(),
        };
    }

    /**
     * Base commune des requêtes de l'accueil du forum : le sujet + sa catégorie
     * + son auteur, chargés en UNE requête SQL (FETCH JOIN via addSelect).
     *
     * Factorisée en méthode privée pour que les trois tris partagent exactement
     * les mêmes jointures : le gabarit lit thread.category.slug / .kitSpace sur
     * chaque ligne, sans requête supplémentaire (pas de N+1).
     */
    private function createIndexQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('t')
            // FETCH JOIN : charge category et author en une seule requête SQL
            ->addSelect('c', 'u')
            ->join('t.category', 'c')
            ->join('t.author', 'u');
    }

    /**
     * Retourne les N threads les plus récents pour le widget "Communauté" de la home.
     *
     * Critères de sélection :
     *   - Tous les threads (pas de filtre de visibilité : pas de champ isHidden en V1).
     *   - Catégorie active uniquement (isActive = true) — on évite les fils de catégories
     *     désactivées qui seraient des liens morts pour les visiteurs de la vitrine.
     *
     * Tri appliqué (même logique que findByCategory) :
     *   1. CASE WHEN lastReplyAt IS NULL → 0 si réponses, 1 si aucune (NULLS LAST manuel).
     *      Raison : PostgreSQL place les NULL en tête avec ORDER BY DESC implicitement.
     *   2. lastReplyAt DESC  → les threads avec activité récente remontent.
     *   3. createdAt DESC    → parmi les threads sans réponse, les plus récents d'abord.
     *
     * Jointures FETCH (addSelect) :
     *   - 'c' (category) : pour accéder à category.name et category.slug sans N+1.
     *   - 'u' (author)   : pour accéder à author.email sans N+1.
     *   On utilise LEFT JOIN et non INNER JOIN pour rester défensif (pas de cascade imprévue),
     *   même si author/category sont NOT NULL en base.
     *
     * Pas de jointure sur les replies : on utilise le compteur dénormalisé repliesCount
     * (maintenu à jour par ForumService) pour éviter une agrégation COUNT côteuse.
     *
     * @return ForumThread[]
     */
    public function findRecentForHome(int $limit = 3): array
    {
        return $this->createQueryBuilder('t')
            // FETCH JOIN catégorie : on a besoin de category.name et category.slug dans Twig
            ->leftJoin('t.category', 'c')
            ->addSelect('c')
            // FETCH JOIN auteur : on a besoin de author.email dans Twig
            ->leftJoin('t.author', 'u')
            ->addSelect('u')
            // Filtre : uniquement les threads des catégories actives
            // (les catégories désactivées sont des "brouillons" admin, pas pour la vitrine)
            ->where('c.isActive = true')
            // Tri 1 : NULLS LAST manuel — threads avec activité (lastReplyAt non-NULL) d'abord
            ->orderBy('CASE WHEN t.lastReplyAt IS NULL THEN 1 ELSE 0 END', 'ASC')
            // Tri 2 : parmi les threads avec activité, le plus récent en tête
            ->addOrderBy('t.lastReplyAt', 'DESC')
            // Tri 3 : pour les threads sans réponse, les plus récemment créés en premier
            ->addOrderBy('t.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Retourne les N derniers threads d'une catégorie (pour les aperçus sur la page d'accueil).
     *
     * Utilisé dans ForumController::index() pour afficher un aperçu de chaque catégorie
     * sans charger tous les threads de chaque catégorie.
     *
     * Correction 2 — même bug NULLS FIRST que findByCategory() — même correction.
     * Les threads sans réponse (lastReplyAt = NULL) ne doivent pas remonter devant
     * les threads avec activité récente dans les aperçus de la page d'accueil.
     *
     * @return ForumThread[]
     */
    public function findLatestByCategory(ForumCategory $category, int $limit = 3): array
    {
        return $this->createQueryBuilder('t')
            ->leftJoin('t.author', 'a')
            ->addSelect('a')
            ->where('t.category = :category')
            ->setParameter('category', $category)
            // Même logique de tri que findByCategory() — cf. commentaires détaillés là-haut
            ->orderBy('t.isPinned', 'DESC')
            ->addOrderBy('CASE WHEN t.lastReplyAt IS NULL THEN 1 ELSE 0 END', 'ASC')
            ->addOrderBy('t.lastReplyAt', 'DESC')
            ->addOrderBy('t.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
