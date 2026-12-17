<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OpportunityApplication;
use App\Entity\Resource;
use App\Entity\User;
use App\Enum\ApplicationStage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Requêtes sur les candidatures de « Mon atelier » (ADR-0040).
 *
 * Convention : ce repository ne contient QUE des lectures. Les règles métier
 * (ajout, changement d'étape, Kanban) vivent dans AtelierService.
 *
 * @extends ServiceEntityRepository<OpportunityApplication>
 */
class OpportunityApplicationRepository extends ServiceEntityRepository
{
    /** Filtre « origine » : opportunités du catalogue Bazaart. */
    public const ORIGIN_BAZAART = 'bazaart';

    /** Filtre « origine » : candidatures trouvées ailleurs. */
    public const ORIGIN_EXTERNAL = 'exterieure';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OpportunityApplication::class);
    }

    /**
     * La candidature de cet artiste pour cette opportunité du catalogue, si elle existe.
     * (Il ne peut y en avoir qu'une : contrainte d'unicité user_id + resource_id.)
     */
    public function findOneByUserAndResource(User $user, Resource $resource): ?OpportunityApplication
    {
        return $this->findOneBy(['user' => $user, 'resource' => $resource]);
    }

    /**
     * Toutes les candidatures d'un artiste, de la plus ancienne à la plus récente
     * (export RGPD et anonymisation).
     *
     * @return list<OpportunityApplication>
     */
    public function findAllForUser(User $user): array
    {
        /** @var list<OpportunityApplication> $result */
        $result = $this->createQueryBuilder('a')
            ->leftJoin('a.resource', 'r')->addSelect('r')
            ->where('a.user = :user')
            ->setParameter('user', $user)
            ->orderBy('a.createdAt', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Toutes les candidatures d'un artiste, prêtes pour le Kanban et la liste mobile.
     *
     * On charge en une seule requête la ressource et son organisme : sans ces
     * JOIN, chaque carte du Kanban déclencherait deux requêtes (titre, organisme),
     * le classique problème « N+1 ».
     *
     * Tri : position dans la colonne, puis la plus récente en premier (une
     * candidature qui vient d'être ajoutée a la position 0 et passe donc en tête
     * de sa colonne, devant une carte plus ancienne de même position).
     *
     * @param string|null $origin ORIGIN_BAZAART, ORIGIN_EXTERNAL ou null (toutes)
     *
     * @return list<OpportunityApplication>
     */
    public function findForBoard(User $user, ?string $origin = null): array
    {
        $qb = $this->createQueryBuilder('a')
            ->leftJoin('a.resource', 'r')->addSelect('r')
            ->leftJoin('r.organization', 'org')->addSelect('org')
            ->where('a.user = :user')
            ->setParameter('user', $user)
            ->orderBy('a.position', 'ASC')
            ->addOrderBy('a.createdAt', 'DESC')
            ->addOrderBy('a.id', 'DESC');

        if ($origin === self::ORIGIN_BAZAART) {
            $qb->andWhere('a.resource IS NOT NULL');
        } elseif ($origin === self::ORIGIN_EXTERNAL) {
            $qb->andWhere('a.resource IS NULL');
        }

        /** @var list<OpportunityApplication> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    /**
     * Candidatures EN COURS d'un artiste (étapes ouvertes), avec ressource et organisme.
     *
     * Sert à la vue d'ensemble et à la tuile du tableau de bord : le tri par date
     * limite se fait ensuite en PHP, car la date qui compte est la plus proche
     * entre l'échéance personnelle et la date officielle de la fiche (voir
     * OpportunityApplication::getEffectiveDeadline()). Un artiste suit au plus
     * quelques dizaines de candidatures ouvertes : charger la liste est sans coût.
     *
     * @return list<OpportunityApplication>
     */
    public function findOpenForUser(User $user): array
    {
        /** @var list<OpportunityApplication> $result */
        $result = $this->createQueryBuilder('a')
            ->leftJoin('a.resource', 'r')->addSelect('r')
            ->leftJoin('r.organization', 'org')->addSelect('org')
            ->where('a.user = :user')
            ->andWhere('a.stage IN (:stages)')
            ->setParameter('user', $user)
            ->setParameter('stages', array_map(
                static fn (ApplicationStage $s): string => $s->value,
                ApplicationStage::openStages(),
            ))
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Les candidatures d'un artiste dans une colonne du Kanban, dans l'ordre affiché.
     *
     * Utilisé pour renuméroter la colonne après un glisser-déposer.
     *
     * @param list<ApplicationStage> $stages les étapes de la colonne (une seule,
     *                                       sauf pour « Résultats » qui en regroupe trois)
     *
     * @return list<OpportunityApplication>
     */
    public function findInColumn(User $user, array $stages): array
    {
        /** @var list<OpportunityApplication> $result */
        $result = $this->createQueryBuilder('a')
            ->where('a.user = :user')
            ->andWhere('a.stage IN (:stages)')
            ->setParameter('user', $user)
            ->setParameter('stages', array_map(static fn (ApplicationStage $s): string => $s->value, $stages))
            ->orderBy('a.position', 'ASC')
            ->addOrderBy('a.createdAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Nombre de candidatures d'un artiste par étape, pour toutes les étapes.
     *
     * Une seule requête GROUP BY. Les étapes sans candidature valent 0, pour que
     * l'affichage n'ait pas à tester l'existence de chaque clé.
     *
     * @return array<string, int> clé = valeur de ApplicationStage
     */
    public function countByStageForUser(User $user): array
    {
        $counts = [];
        foreach (ApplicationStage::cases() as $stage) {
            $counts[$stage->value] = 0;
        }

        // Doctrine convertit normalement la colonne en enum (enumType du mapping) ;
        // on accepte aussi la chaîne brute pour ne dépendre d'aucune version.
        /** @var list<array{stage: ApplicationStage|string, total: int|string}> $rows */
        $rows = $this->createQueryBuilder('a')
            ->select('a.stage AS stage', 'COUNT(a.id) AS total')
            ->where('a.user = :user')
            ->setParameter('user', $user)
            ->groupBy('a.stage')
            ->getQuery()
            ->getResult();

        foreach ($rows as $row) {
            $key = $row['stage'] instanceof ApplicationStage ? $row['stage']->value : $row['stage'];
            $counts[$key] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Vrai si l'artiste a au moins une candidature de cette origine.
     * Sert à cocher la checklist « Bien démarrer ».
     */
    public function userHasApplication(User $user, bool $external): bool
    {
        $qb = $this->createQueryBuilder('a')
            ->select('a.id')
            ->where('a.user = :user')
            ->setParameter('user', $user)
            ->setMaxResults(1);

        $qb->andWhere($external ? 'a.resource IS NULL' : 'a.resource IS NOT NULL');

        return $qb->getQuery()->getOneOrNullResult() !== null;
    }

    /**
     * Vrai si l'artiste a déjà fait avancer une candidature au-delà de
     * « À étudier » ou écrit des notes : troisième case de « Bien démarrer ».
     */
    public function userHasWorkedOnApplication(User $user): bool
    {
        return $this->createQueryBuilder('a')
            ->select('a.id')
            ->where('a.user = :user')
            ->andWhere("a.stage <> :toStudy OR (a.notes IS NOT NULL AND a.notes <> '')")
            ->setParameter('user', $user)
            ->setParameter('toStudy', ApplicationStage::ToStudy->value)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }

    /**
     * Nombre d'artistes qui suivent cette opportunité, toutes étapes confondues :
     * le compteur public « N artistes intéressés » de la fiche (ADR-0040 §4).
     */
    public function countByResource(Resource $resource): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->where('a.resource = :resource')
            ->setParameter('resource', $resource)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
