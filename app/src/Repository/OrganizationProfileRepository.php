<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\OrganizationProfile;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OrganizationProfile>
 */
class OrganizationProfileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrganizationProfile::class);
    }

    /**
     * Trouve le profil organisation d'un utilisateur donné.
     */
    public function findByUser(User $user): ?OrganizationProfile
    {
        return $this->findOneBy(['user' => $user]);
    }

    /**
     * Retourne les profils vérifiés (badge « Vérifiée », posé par le bouton « Vérifier »
     * de /admin/users, AdminController::verifyOrganization()), triés par nom.
     *
     * Sert au compteur des profils vérifiés du tableau de bord admin. Il n'y a
     * pas d'annuaire public des structures : l'annuaire du site est celui des artistes.
     */
    public function findVerified(): array
    {
        return $this->findBy(['isVerified' => true], ['name' => 'ASC']);
    }

    /**
     * Retourne les demandes de compte structure qui attendent la décision de l'équipe
     * (liste admin /admin/structures/pending).
     *
     * Critères (ADR-0044), voir wherePendingApplication() :
     *   - demande envoyée (structureApplicationAt renseignée) ;
     *   - ni validée (isStructurePartner = false) ;
     *   - ni refusée (structureRejectedAt null) : une demande refusée sort de la liste
     *     (D5) et y revient quand la structure la renvoie, puisque
     *     StructureService::applyAsStructure() efface alors la date de refus ;
     *   - compte non supprimé (users.anonymized_at null) : plus personne ne recevrait
     *     la décision d'une demande dont le compte a été anonymisé (RGPD).
     * C'est l'état 'pending' de OrganizationProfile::getStructureApplicationStatus(),
     * pour un compte qui existe encore.
     *
     * Triées par date de candidature croissante (les plus anciennes d'abord)
     * pour que l'admin traite les dossiers par ordre d'arrivée — fair-play.
     *
     * @return OrganizationProfile[]
     */
    public function findPendingStructureApplications(): array
    {
        $qb = $this->createQueryBuilder('op')
            // Charge l'utilisateur associé en même temps (évite le N+1 en Twig).
            // La jointure sert aussi au filtre sur les comptes anonymisés.
            ->leftJoin('op.user', 'u')->addSelect('u');

        return $this->wherePendingApplication($qb)
            // Les dossiers les plus anciens en premier (FIFO)
            ->orderBy('op.structureApplicationAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Compte les demandes de compte structure en attente (badge « Structures » du
     * menu admin, AdminBadgeExtension::getStructuresPending()).
     *
     * Mêmes critères que findPendingStructureApplications() (demande envoyée, ni
     * validée, ni refusée, compte non supprimé), grâce à wherePendingApplication() :
     * le badge reste égal à la longueur de la liste. Simple COUNT SQL : on ne charge
     * aucune entité en mémoire, juste un nombre.
     *
     * @return int Nombre de demandes en attente
     */
    public function countPendingStructureApplications(): int
    {
        $qb = $this->createQueryBuilder('op')
            ->select('COUNT(op.id)')
            // Jointure nécessaire au filtre sur les comptes anonymisés.
            // op.user n'est jamais null (colonne NOT NULL) : la jointure interne ne
            // perd aucune ligne.
            ->innerJoin('op.user', 'u');

        return (int) $this->wherePendingApplication($qb)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Critères d'une demande « en attente », écrits une seule fois pour que la liste
     * admin et le badge du menu ne puissent pas diverger (ADR-0044).
     *
     * L'appelant doit avoir joint le compte sous l'alias 'u' (filtre RGPD).
     * Aucun paramètre construit à partir des données : uniquement des conditions fixes.
     */
    private function wherePendingApplication(QueryBuilder $qb): QueryBuilder
    {
        return $qb
            // Demande envoyée (ou renvoyée après un refus)…
            ->andWhere('op.structureApplicationAt IS NOT NULL')
            // … pas encore validée…
            ->andWhere('op.isStructurePartner = false')
            // … pas refusée (un refus garde la date de demande, ADR-0044 D5)…
            ->andWhere('op.structureRejectedAt IS NULL')
            // … et dont le compte n'a pas été anonymisé (RGPD).
            ->andWhere('u.anonymizedAt IS NULL');
    }

    /**
     * Retourne les structures partenaires actives (isStructurePartner = true), triées
     * par nom, avec leur compte (jointure, pas de N+1).
     *
     * Aucun appelant aujourd'hui : il n'existe ni annuaire des structures ni liste
     * admin des structures validées (ADR-0044 n'en crée pas).
     *
     * @return OrganizationProfile[]
     */
    public function findActiveStructures(): array
    {
        return $this->createQueryBuilder('op')
            ->leftJoin('op.user', 'u')->addSelect('u')
            ->where('op.isStructurePartner = true')
            ->orderBy('op.name', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
