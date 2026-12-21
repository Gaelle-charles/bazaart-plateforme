<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ArtistProfile;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repository pour les requêtes spécifiques à ArtistProfile.
 * Les méthodes de base (find, findBy, etc.) sont héritées de ServiceEntityRepository.
 *
 * @extends ServiceEntityRepository<ArtistProfile>
 */
class ArtistProfileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ArtistProfile::class);
    }

    /**
     * Trouve le profil artiste d'un utilisateur donné.
     * Retourne null si l'utilisateur n'a pas encore créé de profil artiste.
     */
    public function findByUser(User $user): ?ArtistProfile
    {
        return $this->findOneBy(['user' => $user]);
    }

    /**
     * Retourne tous les profils artistes pour l'annuaire public.
     * Triés alphabétiquement par nom d'affichage.
     *
     * Comptes anonymisés (RGPD) : leurs profils sont ÉCARTÉS (cf. onlyPubliclyVisible()).
     * La même liste alimente le choix « Artiste présenté·e » du formulaire d'article
     * (ArticleService::getFormChoices()) : on ne peut donc pas non plus consacrer
     * un nouvel article au profil d'un compte supprimé.
     *
     * Optimisation N+1 via FETCH JOIN :
     *   - JOIN 'ap.user'        → évite 1 requête par profil pour charger l'utilisateur
     *   - JOIN 'ap.disciplines' → évite 1 requête par profil pour charger les disciplines
     *
     * Sans ces JOINs, afficher 50 profils avec leurs disciplines = 51+ requêtes SQL.
     * Avec les JOINs = 1 seule requête (jointure).
     *
     * Note Doctrine : on ne peut faire qu'un seul JOIN de collection (ManyToMany)
     * par requête pour éviter les doublons de résultats. Ici on en a un seul (disciplines),
     * donc pas de risque de produit cartésien incontrôlé.
     *
     * @return ArtistProfile[]
     */
    public function findAllForDirectory(): array
    {
        $qb = $this->createQueryBuilder('ap')
            ->leftJoin('ap.user', 'u')->addSelect('u')
            // Fetch join sur la collection disciplines — charge toutes les disciplines
            // en une seule requête plutôt qu'une requête par profil (problème N+1)
            ->leftJoin('ap.disciplines', 'd')->addSelect('d')
            ->orderBy('ap.displayName', 'ASC');

        $this->onlyPubliclyVisible($qb, 'u');

        return $qb->getQuery()->getResult();
    }

    /**
     * Retourne le profil d'id $id s'il peut être montré aux autres membres,
     * sinon null (profil inexistant OU compte anonymisé).
     *
     * Utilisé par la page publique /profile/artist/{id} : le contrôleur répond 404
     * quand cette méthode renvoie null. Les deux cas donnent volontairement la même
     * réponse, pour qu'on ne puisse pas deviner qu'un compte a existé puis a été
     * supprimé.
     *
     * Pourquoi une requête dédiée plutôt que find() suivi d'un test en PHP ?
     *   L'annuaire et la page publique partagent ainsi la même condition
     *   (onlyPubliclyVisible()), écrite une seule fois dans ce repository.
     */
    public function findPubliclyVisible(int $id): ?ArtistProfile
    {
        $qb = $this->createQueryBuilder('ap')
            // innerJoin + addSelect : l'utilisateur est chargé dans la même requête
            // (le gabarit lit profile.user pour le bouton « Envoyer un message »).
            ->innerJoin('ap.user', 'u')->addSelect('u')
            ->andWhere('ap.id = :id')
            ->setParameter('id', $id);

        $this->onlyPubliclyVisible($qb, 'u');

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Ajoute à la requête la condition « compte non anonymisé ».
     *
     * C'est la traduction en DQL de ArtistProfile::isPubliclyVisible() :
     * un profil n'est montrable que si User::$anonymizedAt est NULL.
     * Si la règle change un jour, changer les deux.
     *
     * @param string $userAlias Alias DQL de la jointure vers User dans $qb (ex. 'u')
     */
    private function onlyPubliclyVisible(QueryBuilder $qb, string $userAlias): void
    {
        $qb->andWhere(sprintf('%s.anonymizedAt IS NULL', $userAlias));
    }
}
