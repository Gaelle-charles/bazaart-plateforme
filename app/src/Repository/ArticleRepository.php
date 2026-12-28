<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Article;
use App\Entity\User;
use App\Enum\ArticleRubrique;
use App\Enum\ArticleStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Article>
 */
class ArticleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Article::class);
    }

    /**
     * Retourne tous les articles publiés, du plus récent au plus ancien.
     * On charge l'auteur et son profil artiste en une seule requête (évite le N+1).
     *
     * @return Article[]
     */
    public function findPublished(
        ?ArticleRubrique $rubrique = null,
        ?int $disciplineId = null,
        ?int $artistId = null,
        ?\DateTimeImmutable $month = null,
    ): array {
        $qb = $this->createQueryBuilder('a')
            ->leftJoin('a.author', 'u')->addSelect('u')
            ->leftJoin('u.artistProfile', 'ap')->addSelect('ap')
            // Discipline et artiste présenté : chargés avec l'article pour
            // éviter une requête par ligne dans la liste (problème N+1).
            ->leftJoin('a.discipline', 'd')->addSelect('d')
            ->leftJoin('a.featuredArtist', 'fa')->addSelect('fa')
            // Compte de l'artiste présenté : ArticleService le lit (isPubliclyVisible())
            // pour écarter du filtre « par artiste » les comptes anonymisés (RGPD).
            ->leftJoin('fa.user', 'fau')->addSelect('fau')
            ->where('a.status = :status')
            ->setParameter('status', ArticleStatus::Published)
            ->orderBy('a.publishedAt', 'DESC');

        // Page rubrique : on ne garde que les articles de cette rubrique.
        // Sans rubrique (index général), tous les articles publiés sortent,
        // y compris ceux qui n'ont pas de rubrique.
        if ($rubrique !== null) {
            $qb->andWhere('a.rubrique = :rubrique')
               ->setParameter('rubrique', $rubrique);
        }
        if ($disciplineId !== null) {
            $qb->andWhere('d.id = :disciplineId')->setParameter('disciplineId', $disciplineId);
        }
        if ($artistId !== null) {
            $qb->andWhere('fa.id = :artistId')->setParameter('artistId', $artistId);
        }
        // Filtre par date = un mois de publication : du 1er du mois (inclus)
        // au 1er du mois suivant (exclu). Une comparaison de bornes utilise
        // l'index et évite les fonctions de date propres à PostgreSQL.
        if ($month !== null) {
            $start = $month->modify('first day of this month')->setTime(0, 0);
            $qb->andWhere('a.publishedAt >= :monthStart AND a.publishedAt < :monthEnd')
               ->setParameter('monthStart', $start)
               ->setParameter('monthEnd', $start->modify('+1 month'));
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Retourne un article publié par son slug.
     * Utilisé pour la page de détail : /articles/mon-article
     */
    public function findPublishedBySlug(string $slug): ?Article
    {
        return $this->createQueryBuilder('a')
            ->leftJoin('a.author', 'u')->addSelect('u')
            ->leftJoin('u.artistProfile', 'ap')->addSelect('ap')
            ->where('a.slug = :slug')
            ->andWhere('a.status = :status')
            ->setParameter('slug', $slug)
            ->setParameter('status', ArticleStatus::Published)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Retourne tous les articles d'un auteur donné (brouillons inclus).
     * Utilisé dans "Mes articles" pour que l'auteur voie aussi ses brouillons.
     *
     * @return Article[]
     */
    public function findByAuthor(User $author): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.author = :author')
            ->setParameter('author', $author)
            ->orderBy('a.updatedAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Retourne tous les articles (publiés + brouillons) pour l'admin.
     *
     * @return Article[]
     */
    public function findAllForAdmin(): array
    {
        return $this->createQueryBuilder('a')
            ->leftJoin('a.author', 'u')->addSelect('u')
            ->leftJoin('u.artistProfile', 'ap')->addSelect('ap')
            ->orderBy('a.updatedAt', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
