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
 * UserLoaderInterface : c'est ce dépôt qui charge le compte à la connexion
 * (formulaire, « se souvenir de moi »), via loadUserByIdentifier(). Le fournisseur
 * d'utilisateurs de security.yaml n'a donc plus de `property: email` (ADR-0045).
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface, UserLoaderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Retrouve un compte par son adresse email, sans tenir compte des majuscules
     * (ADR-0045) : « Alice@Exemple.fr » et « alice@exemple.fr » désignent le même
     * compte.
     *
     * POURQUOI ?
     *   Les adresses sont enregistrées telles qu'elles ont été saisies à
     *   l'inscription, majuscules comprises. Avec une recherche exacte
     *   (findOneBy(['email' => …])), une personne inscrite en « Alice@… » qui tape
     *   « alice@… » ne pouvait ni se connecter ni réinitialiser son mot de passe,
     *   et la connexion Google lui créait un second compte. Toutes les recherches
     *   de compte par adresse passent donc par cette méthode.
     *
     * Les adresses enregistrées ne changent pas (pas de migration) : la comparaison
     * met les deux valeurs en minuscules, avec LOWER() de PostgreSQL des deux
     * côtés. Mêmes règles pour les deux, donc pas d'écart entre un strtolower()
     * côté PHP et LOWER() côté base, par exemple sur les lettres accentuées.
     *
     * DOUBLONS : avant cette méthode, l'inscription comparait les adresses à
     * l'identique. Deux comptes peuvent donc ne différer que par les majuscules.
     * Dans ce cas :
     *   1. le compte dont l'adresse est EXACTEMENT celle tapée l'emporte ;
     *   2. sinon, le plus ancien (plus petit id) : un choix stable, toujours le même.
     *
     * Pas d'index sur LOWER(email) : la table users reste petite, le parcours
     * complet coûte quelques millisecondes. Si elle grossit beaucoup, une migration
     * pourra ajouter l'index (CREATE INDEX … ON users (LOWER(email))).
     *
     * @param string $email Adresse saisie (les espaces autour sont ignorés)
     */
    public function findOneByEmailIgnoringCase(string $email): ?User
    {
        $email = trim($email);

        if ($email === '') {
            return null;
        }

        /** @var list<User> $candidates */
        $candidates = $this->createQueryBuilder('u')
            ->andWhere('LOWER(u.email) = LOWER(:email)')
            ->setParameter('email', $email)
            ->orderBy('u.id', 'ASC')
            ->getQuery()
            ->getResult();

        // 1. Adresse identique, majuscules comprises
        foreach ($candidates as $candidate) {
            if ($candidate->getEmail() === $email) {
                return $candidate;
            }
        }

        // 2. Sinon le plus ancien (tri par id croissant), ou null si aucun compte
        return $candidates[0] ?? null;
    }

    /**
     * Chargement du compte à la connexion (UserLoaderInterface).
     *
     * Appelée par Symfony Security avec l'identifiant saisi dans le formulaire de
     * connexion, ou celui enregistré dans le cookie « se souvenir de moi ».
     * Même recherche que partout ailleurs : insensible aux majuscules.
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
