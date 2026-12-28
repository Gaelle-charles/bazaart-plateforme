<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @extends ServiceEntityRepository<User>
 *
 * UserLoaderInterface : c'est ce repository qui charge le compte à la connexion
 * (voir loadUserByIdentifier() et le fournisseur « entity » de security.yaml).
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface, UserLoaderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Retrouve un compte par son adresse email SANS tenir compte des majuscules
     * (ADR-0044) : « Alice@Exemple.fr », « alice@exemple.fr » et « ALICE@EXEMPLE.FR »
     * désignent le même compte.
     *
     * POURQUOI ?
     *   L'adresse est enregistrée telle qu'elle a été tapée à l'inscription, et un
     *   téléphone met souvent une majuscule à la première lettre. Une recherche
     *   exacte (findOneBy) ratait le compte dès que la personne retapait son adresse
     *   autrement : pas d'email de réinitialisation, connexion refusée, et un
     *   deuxième compte, vide, créé à la connexion Google (Google renvoie en général
     *   l'adresse en minuscules).
     *
     * EN DEUX ÉTAPES :
     *   1. Recherche EXACTE d'abord. Elle utilise l'index unique de la colonne email
     *      (rapide) et, si deux comptes ne diffèrent que par la casse (doublons créés
     *      avant cette correction), elle garde celui écrit exactement comme la saisie.
     *   2. Sinon, comparaison en minuscules des deux côtés, faite par PostgreSQL :
     *      LOWER(u.email) = LOWER(:email). Les deux adresses passent ainsi par la
     *      même fonction, avec les mêmes règles. S'il reste plusieurs comptes, on
     *      prend le plus ancien (plus petit id) : le résultat est toujours le même.
     *
     * Les espaces autour de la saisie sont retirés (trim), comme à l'inscription.
     *
     * Utilisée par : la connexion (loadUserByIdentifier() ci-dessous), la connexion
     * Google, le contrôle des doublons à l'inscription, « Mot de passe oublié », le
     * renvoi du lien de confirmation et la commande app:promote-admin.
     *
     * @param string $email Adresse saisie, avec ou sans majuscules
     * @return User|null null si aucun compte n'a cette adresse
     */
    public function findOneByEmailIgnoringCase(string $email): ?User
    {
        $email = trim($email);
        if ($email === '') {
            return null;
        }

        // ── 1. Recherche exacte (index unique sur users.email) ────────────────
        $user = $this->findOneBy(['email' => $email]);
        if ($user !== null) {
            return $user;
        }

        // ── 2. Recherche sans tenir compte des majuscules ─────────────────────
        // setMaxResults(1) + orderBy(id) : un seul compte, toujours le même,
        // même s'il existe des doublons qui ne diffèrent que par la casse.
        /** @var User|null $user */
        $user = $this->createQueryBuilder('u')
            ->andWhere('LOWER(u.email) = LOWER(:email)')
            ->setParameter('email', $email)
            ->orderBy('u.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $user;
    }

    /**
     * Charge le compte qui se connecte, avec le formulaire de connexion
     * (form_login) ou avec le cookie « se souvenir de moi » (remember_me).
     *
     * CONVENTION SYMFONY : dans security.yaml, le fournisseur « entity » n'a pas
     * d'option « property: email ». Symfony appelle alors cette méthode, à
     * condition que le repository implémente UserLoaderInterface. C'est la façon
     * documentée de charger l'utilisateur avec sa propre requête. Avec
     * « property: email », Symfony faisait un findOneBy(['email' => …]) exact.
     *
     * Retourner null veut dire « compte introuvable » : Symfony affiche alors son
     * message habituel d'identifiants invalides, sans dire si l'adresse existe.
     */
    public function loadUserByIdentifier(string $identifier): ?User
    {
        return $this->findOneByEmailIgnoringCase($identifier);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    /**
     * Retrouve un utilisateur par le hash SHA-256 de son token de réinitialisation.
     *
     * Cette méthode est appelée par PasswordResetService::validateToken() et
     * PasswordResetService::resetPassword() pour vérifier la validité d'un token.
     *
     * Pourquoi chercher par hash et pas par token en clair ?
     *   → Le token en clair n'est jamais stocké en BDD (sécurité).
     *   → On calcule hash('sha256', $token) côté service AVANT d'interroger la BDD.
     *   → L'index idx_users_reset_token_hash sur cette colonne rend la requête rapide.
     *
     * @param string $tokenHash Le hash SHA-256 du token (64 chars hexa)
     * @return User|null null si aucun utilisateur ne correspond à ce hash
     */
    public function findByResetTokenHash(string $tokenHash): ?User
    {
        // Recherche directe sur le hash — findOneBy utilise l'index automatiquement
        return $this->findOneBy(['resetTokenHash' => $tokenHash]);
    }

    /**
     * Utilisateurs possédant EXPLICITEMENT un rôle dans users.roles
     * (ex. ROLE_PROJECT pour les membres de l'Espace projets — ADR-0037).
     *
     * POURQUOI du SQL natif ?
     *   La colonne roles est de type JSON : le DQL de Doctrine ne sait pas
     *   interroger l'intérieur d'un JSON. On utilise l'opérateur PostgreSQL `@>`
     *   (« contient ») sur un cast jsonb, puis on recharge les entités par ID.
     *
     * ATTENTION : la hiérarchie des rôles (security.yaml) n'est PAS appliquée ici,
     * seul le contenu brut de la colonne compte. C'est voulu : ROLE_PROJECT n'est
     * hérité par aucun autre rôle.
     *
     * Les comptes anonymisés (RGPD) sont exclus.
     *
     * @return list<User> triés par prénom puis email
     */
    public function findByRole(string $role): array
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM users WHERE CAST(roles AS jsonb) @> CAST(:role AS jsonb) AND anonymized_at IS NULL',
            ['role' => json_encode([$role], JSON_THROW_ON_ERROR)],
        );

        if ($ids === []) {
            return [];
        }

        $users = $this->findBy(['id' => $ids]);
        usort($users, static fn (User $a, User $b): int => [mb_strtolower($a->getFirstName() ?? ''), $a->getEmail()]
            <=> [mb_strtolower($b->getFirstName() ?? ''), $b->getEmail()]);

        return $users;
    }

    /**
     * Comptes supprimés (anonymisés), du plus ancien au plus récent.
     *
     * Utilisé par la commande app:rgpd:effacer-comptes-supprimes.
     *
     * @return list<User>
     */
    public function findAnonymized(): array
    {
        /** @var list<User> $users */
        $users = $this->createQueryBuilder('u')
            ->where('u.anonymizedAt IS NOT NULL')
            ->orderBy('u.anonymizedAt', 'ASC')
            ->addOrderBy('u.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $users;
    }

    /**
     * Comptes sans connexion depuis $limit, pas encore prévenus (ADR-0042).
     *
     * Un compte qui ne s'est jamais connecté depuis la mise en place de la date
     * de dernière connexion compte à partir de sa création. Les exclusions
     * (comptes de l'équipe, abonnement en cours) sont appliquées par
     * InactiveAccountService, qui décide.
     *
     * @return list<User>
     */
    public function findInactiveNotWarned(\DateTimeInterface $limit): array
    {
        /** @var list<User> $users */
        $users = $this->createQueryBuilder('u')
            ->where('u.anonymizedAt IS NULL')
            ->andWhere('u.inactivityWarningSentAt IS NULL')
            ->andWhere('COALESCE(u.lastLoginAt, u.createdAt) <= :limit')
            ->setParameter('limit', $limit)
            ->orderBy('u.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $users;
    }

    /**
     * Comptes prévenus de leur inactivité avant $limit (ADR-0042).
     *
     * Une connexion après l'e-mail remet la date d'envoi à vide
     * (RecordLastLoginListener) : ces comptes ne se sont donc pas reconnectés
     * depuis.
     *
     * @return list<User>
     */
    public function findWarnedOfInactivityBefore(\DateTimeInterface $limit): array
    {
        /** @var list<User> $users */
        $users = $this->createQueryBuilder('u')
            ->where('u.anonymizedAt IS NULL')
            ->andWhere('u.inactivityWarningSentAt IS NOT NULL')
            ->andWhere('u.inactivityWarningSentAt < :limit')
            ->setParameter('limit', $limit)
            ->orderBy('u.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $users;
    }
}
