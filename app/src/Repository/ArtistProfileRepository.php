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
     * Profils de l'annuaire des artistes (/profile/artist/directory) : seulement les
     * comptes qui ont ROLE_ARTIST en base (pas par héritage admin) et qui ne sont pas
     * anonymisés (ADR-0044, D6). Une structure validée qui avait un profil artiste
     * n'y apparaît donc plus. Triés alphabétiquement par nom d'affichage.
     *
     * Comptes anonymisés (RGPD) : leurs profils sont ÉCARTÉS (cf. onlyPubliclyVisible()).
     * Le formulaire d'article ne lit pas cette liste mais findAllOrderedByName(), qui
     * écarte aussi les comptes supprimés.
     *
     * Optimisation N+1 via FETCH JOIN, comme avant ADR-0044 :
     *   - JOIN 'ap.user'        → évite 1 requête par profil pour charger l'utilisateur
     *                             (et sert aux deux filtres ci-dessous)
     *   - JOIN 'ap.disciplines' → évite 1 requête par profil pour charger les disciplines
     *
     * Sans ces JOINs, afficher 50 profils avec leurs disciplines = 51+ requêtes SQL.
     * Avec les JOINs = 1 seule requête (jointure).
     *
     * Note Doctrine : on ne peut faire qu'un seul JOIN de collection (ManyToMany)
     * par requête pour éviter les doublons de résultats. Ici on en a un seul (disciplines),
     * donc pas de risque de produit cartésien incontrôlé.
     *
     * Le filtre sur les rôles est fait en PHP, sur le résultat de cette requête unique :
     *   - users.roles est une colonne json que DQL ne sait pas interroger (pas
     *     d'opérateur @>), et le compte est déjà chargé par la jointure ;
     *   - ni SQL natif ni liste IN (:ids) : une liste d'identifiants grossirait avec
     *     la plateforme, et aucun paramètre n'est construit à partir des données ;
     *   - le filtre lit getStoredRoles() et non isGranted() : il porte sur d'autres
     *     comptes que le compte connecté, et un admin n'apparaît dans l'annuaire que
     *     s'il a ROLE_ARTIST stocké (le cas de presque tous les admins aujourd'hui).
     * Le volume reste celui d'avant (pas de pagination).
     *
     * Le test « compte non anonymisé » figure dans la requête (onlyPubliclyVisible())
     * ET dans le filtre PHP (ArtistProfile::isPubliclyVisible()) : le premier évite de
     * charger les comptes supprimés, le second garde la règle lisible en un seul endroit.
     *
     * @return list<ArtistProfile>
     */
    public function findAllForDirectory(): array
    {
        $qb = $this->createQueryBuilder('ap')
            // Jointure interne : ArtistProfile::$user n'est jamais null (colonne NOT NULL).
            ->innerJoin('ap.user', 'u')->addSelect('u')
            // Fetch join sur la collection disciplines — charge toutes les disciplines
            // en une seule requête plutôt qu'une requête par profil (problème N+1)
            ->leftJoin('ap.disciplines', 'd')->addSelect('d')
            ->orderBy('ap.displayName', 'ASC');

        // Comptes supprimés (RGPD) écartés dès la requête.
        $this->onlyPubliclyVisible($qb, 'u');

        /** @var list<ArtistProfile> $profiles */
        $profiles = $qb->getQuery()->getResult();

        // array_filter() garde les clés d'origine : array_values() remet une liste.
        return array_values(array_filter(
            $profiles,
            static fn (ArtistProfile $profile): bool => $profile->isPubliclyVisible()
                && in_array('ROLE_ARTIST', $profile->getUser()->getStoredRoles(), true),
        ));
    }

    /**
     * Profils artistes des comptes non supprimés, triés par nom d'affichage : liste
     * « Artiste présenté·e dans l'article » du formulaire d'article admin
     * (ArticleService::getFormChoices()).
     *
     * SANS le filtre sur les rôles de l'annuaire (ADR-0044) : un article déjà publié
     * doit garder son artiste dans la liste, même si ce compte est devenu une
     * structure. Sinon, le formulaire de modification ne pourrait plus présélectionner
     * l'artiste enregistré, et un simple enregistrement le retirerait de l'article.
     *
     * AVEC le filtre « compte non anonymisé » (RGPD, cf. onlyPubliclyVisible()) : on ne
     * peut pas consacrer un nouvel article au profil d'un compte supprimé.
     *
     * @return ArtistProfile[]
     */
    public function findAllOrderedByName(): array
    {
        $qb = $this->createQueryBuilder('ap')
            // Jointure interne : ArtistProfile::$user n'est jamais null (colonne NOT NULL).
            ->innerJoin('ap.user', 'u')->addSelect('u')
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
