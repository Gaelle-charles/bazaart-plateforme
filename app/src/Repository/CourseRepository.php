<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Course;
use App\Enum\CourseLevel;
use App\Enum\CourseType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repository pour les formations (Course).
 *
 * Centralise toutes les requêtes liées au catalogue de formations.
 * Les controllers et services ne font jamais de DQL/SQL directement :
 * ils appellent les méthodes de ce repository.
 *
 * @extends ServiceEntityRepository<Course>
 */
class CourseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Course::class);
    }

    /**
     * Retourne toutes les formations publiées (hors événements, qui ont leur page
     * /evenements), triées par date de publication décroissante.
     * Utilisé pour le catalogue public /formations.
     *
     * @return Course[]
     */
    public function findAllPublished(): array
    {
        return $this->createQueryBuilder('c')
            ->where('c.isPublished = true')
            // Le catalogue ne contient QUE des formations : les événements
            // (type EVENEMENT) ont leur propre page /evenements.
            ->andWhere('c.type != :eventType')
            ->setParameter('eventType', CourseType::EVENEMENT)
            ->orderBy('c.publishedAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Catalogue public filtré par les pilules de /formations (annexe D du kit) :
     * TOUT · DÉBUTANT · INTERMÉDIAIRE · … · GRATUIT.
     *
     * Les deux filtres sont optionnels et se cumulent (niveau ET gratuit) :
     *   - $level    : null = tous les niveaux ;
     *   - $freeOnly : true = uniquement les formations gratuites.
     * Sans filtre, le résultat est identique à findAllPublished().
     *
     * « Gratuite » = prix absent (NULL) ou égal à 0 : c'est exactement la règle
     * de Course::getFormattedPrice() et de la pastille « GRATUIT » du gabarit.
     * Si cette règle change un jour, il faut la changer aux trois endroits.
     *
     * Les paramètres arrivent déjà validés (un CourseLevel, un booléen) :
     * aucune chaîne venue de l'URL n'est injectée dans la requête.
     *
     * @return Course[]
     */
    public function findPublishedFiltered(?CourseLevel $level = null, bool $freeOnly = false): array
    {
        $qb = $this->createQueryBuilder('c')
            ->where('c.isPublished = true')
            // Le catalogue ne contient QUE des formations : les événements
            // (type EVENEMENT) ont leur propre page /evenements.
            ->andWhere('c.type != :eventType')
            ->setParameter('eventType', CourseType::EVENEMENT)
            ->orderBy('c.publishedAt', 'DESC');

        if ($level !== null) {
            // Doctrine convertit lui-même l'enum en sa valeur stockée ('beginner'…)
            $qb->andWhere('c.level = :level')
                ->setParameter('level', $level);
        }

        if ($freeOnly) {
            $qb->andWhere('c.priceInCents IS NULL OR c.priceInCents = 0');
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Niveaux réellement présents parmi les formations publiées, dans l'ordre
     * pédagogique de l'enum (Débutant, Intermédiaire, Avancé).
     *
     * Sert à ne dessiner QUE les pilules utiles : une pilule « Avancé » qui
     * mènerait à une liste vide serait une fausse promesse. Elle apparaîtra
     * toute seule le jour où une formation de ce niveau sera publiée.
     *
     * getSingleColumnResult() renvoie une liste plate de valeurs. Selon la
     * version de Doctrine, ces valeurs sont des chaînes ('beginner') ou déjà
     * des CourseLevel : on gère les deux pour ne pas dépendre de ce détail.
     *
     * @return CourseLevel[]
     */
    public function findPublishedLevels(): array
    {
        $rows = $this->createQueryBuilder('c')
            ->select('DISTINCT c.level')
            ->where('c.isPublished = true')
            // Le catalogue ne contient QUE des formations : les événements
            // (type EVENEMENT) ont leur propre page /evenements.
            ->andWhere('c.type != :eventType')
            ->setParameter('eventType', CourseType::EVENEMENT)
            ->getQuery()
            ->getSingleColumnResult();

        $present = [];
        foreach ($rows as $row) {
            $level = $row instanceof CourseLevel ? $row : CourseLevel::tryFrom((string) $row);
            if ($level !== null) {
                $present[$level->value] = true;
            }
        }

        // On repart de cases() pour garantir l'ordre Débutant → Avancé,
        // quel que soit l'ordre renvoyé par la base.
        return array_values(array_filter(
            CourseLevel::cases(),
            static fn (CourseLevel $level): bool => isset($present[$level->value]),
        ));
    }

    /**
     * Existe-t-il au moins une formation gratuite publiée ?
     *
     * Même idée que findPublishedLevels() : la pilule « Gratuit » n'est
     * proposée que si elle mène quelque part. COUNT() plutôt que de charger
     * les entités : on n'a besoin que d'un oui/non.
     */
    public function hasPublishedFreeCourse(): bool
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->where('c.isPublished = true')
            // Le catalogue ne contient QUE des formations : les événements
            // (type EVENEMENT) ont leur propre page /evenements.
            ->andWhere('c.type != :eventType')
            ->setParameter('eventType', CourseType::EVENEMENT)
            ->andWhere('c.priceInCents IS NULL OR c.priceInCents = 0')
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    /**
     * Recherche une formation publiée par son slug.
     * Utilisé pour la route /formations/{slug}.
     * null si la formation n'existe pas ou n'est pas publiée.
     */
    public function findPublishedBySlug(string $slug): ?Course
    {
        return $this->createQueryBuilder('c')
            ->where('c.slug = :slug')
            ->andWhere('c.isPublished = true')
            ->setParameter('slug', $slug)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Retourne toutes les formations avec leurs modules et leçons en une seule requête SQL.
     *
     * Pourquoi cette méthode existe :
     *   La liste admin (/admin/formations) itère sur courses → modules → lessons
     *   dans le template Twig. Sans FETCH JOIN, Doctrine charge chaque relation
     *   de façon "lazy" : 1 requête pour les formations, puis 1 par module pour
     *   ses leçons, etc. Avec N formations ayant M modules chacune, cela fait
     *   1 + N + N*M requêtes (problème N+1).
     *
     * Solution : leftJoin + addSelect force Doctrine à hydrater les collections
     *   en une seule requête SQL avec des JOINs.
     *   "leftJoin" (et non "join") car une formation peut n'avoir aucun module
     *   (brouillon vide) — on veut quand même la voir dans la liste.
     *
     * Tri :
     *   - formations par createdAt DESC (plus récentes d'abord)
     *   - modules par orderPosition ASC (ordre pédagogique)
     *   - leçons par orderPosition ASC (idem)
     *
     * @return Course[]
     */
    public function findAllWithModulesAndLessons(): array
    {
        return $this->createQueryBuilder('c')
            // Jointure gauche sur les modules de chaque formation
            // 'm' est l'alias utilisable dans le reste de la requête
            ->leftJoin('c.modules', 'm')
            // addSelect inclut les modules dans l'hydratation Doctrine
            // (sans addSelect, le leftJoin filtre en SQL mais Doctrine
            //  ne charge pas les entités jointes → lazy-load toujours actif)
            ->addSelect('m')
            // Jointure gauche sur les leçons de chaque module
            ->leftJoin('m.lessons', 'l')
            ->addSelect('l')
            // Tri des formations : plus récentes d'abord
            ->orderBy('c.createdAt', 'DESC')
            // Tri des modules : ordre pédagogique
            ->addOrderBy('m.orderPosition', 'ASC')
            // Tri des leçons : ordre pédagogique dans le module
            ->addOrderBy('l.orderPosition', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Retourne les événements publiés À VENIR, du plus proche au plus lointain.
     * Utilisé pour l'agenda public /evenements (via EventAgendaService).
     *
     * Un « événement » est une formation dont le type vaut CourseType::EVENEMENT
     * (atelier, soirée, rencontre… en visio ou en présentiel, avec une date).
     *
     * Filtres :
     *   - isPublished = true : jamais de brouillon sur une page publique ;
     *   - type = EVENEMENT   : les formations « contenu » n'ont pas de date ;
     *   - eventStartAt >= maintenant : un événement passé sort de l'agenda.
     *     (Conséquence : un événement sans date de début n'apparaît pas non plus,
     *     car en SQL une comparaison avec NULL n'est jamais vraie.)
     *
     * Les valeurs passent par setParameter() : Doctrine les échappe lui-même,
     * ce qui protège des injections SQL, et sait convertir l'enum en sa valeur
     * stockée ('event').
     *
     * @return Course[]
     */
    public function findUpcomingEvents(): array
    {
        return $this->createQueryBuilder('c')
            ->where('c.isPublished = true')
            ->andWhere('c.type = :type')
            ->setParameter('type', CourseType::EVENEMENT)
            ->andWhere('c.eventStartAt >= :now')
            ->setParameter('now', new \DateTimeImmutable())
            // Tri croissant : le prochain rendez-vous en premier.
            ->orderBy('c.eventStartAt', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
