<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CourseProposal;
use App\Entity\ForumReply;
use App\Entity\Live;
use App\Entity\LiveAttendee;
use App\Entity\MatchConsultation;
use App\Entity\Notification;
use App\Entity\ResourceAlert;
use App\Entity\ResourceFavorite;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\NotificationType;
use App\Exception\SubscriptionCancellationException;
use App\Repository\ConversationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Stripe\Exception\ExceptionInterface as StripeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * AccountErasureService — efface les données personnelles d'un compte supprimé
 * et arrête ses abonnements.
 *
 * Décision de Gaëlle (ADR-0041, 21/12/2026) : faire « ce qui se fait en général
 * pour une suppression de compte ». Concrètement :
 *
 *   EFFACÉ
 *     - le prénom, le nom, ce que la personne cherchait sur Bazaart, le jeton
 *       de mot de passe oublié ;
 *     - le profil artiste : nom affiché (remplacé par « Compte supprimé »), bio,
 *       ville, liens, fichier photo ;
 *     - le profil de structure : nom (remplacé par « Compte supprimé »), SIRET,
 *       description, site, e-mail de contact, ville, fichier logo ;
 *     - ce qui ne servait qu'à elle : notifications reçues, favoris, alerte,
 *       historique de matching, inscriptions aux lives à venir ;
 *     - ses propositions de formation (mini-bio, lien de portfolio) ;
 *     - son nom dans les notifications reçues par les autres membres.
 *
 *   GARDÉ
 *     - ses contenus publiés (posts, commentaires, messages, forum, ressources),
 *       affichés sous « Compte supprimé » (User::getPublicName()) ;
 *     - l'historique de ses paiements et abonnements (obligation comptable) ;
 *     - les disciplines et le statut juridique du profil artiste : ils
 *       n'identifient personne et servent aux statistiques.
 *
 *   ARRÊTÉ
 *     - ses abonnements en cours, chez Stripe : plus aucun prélèvement.
 *
 * L'e-mail, le mot de passe et les rôles sont remplacés par
 * RgpdService::anonymizeUser(), qui appelle ce service.
 */
class AccountErasureService
{
    /**
     * Statuts Stripe d'un abonnement terminé : plus rien ne peut être prélevé.
     * Tous les autres (actif, essai, impayé, en pause…) peuvent encore donner
     * lieu à un prélèvement.
     */
    private const ENDED_SUBSCRIPTION_STATUSES = ['canceled', 'incomplete_expired'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ConversationRepository $conversationRepository,
        private readonly StripeService $stripeService,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {}

    /**
     * Arrête chez Stripe les abonnements encore en cours : plus aucun prélèvement.
     *
     * À appeler AVANT tout effacement : si Stripe ne répond pas, la méthode lève
     * une exception et la suppression du compte n'a pas lieu. Sinon la personne,
     * qui ne peut plus se connecter, continuerait d'être prélevée.
     *
     * L'abonnement s'arrête tout de suite, sans remboursement de la période en
     * cours (CGU, article 11.3). Sa ligne reste en base, passée à « canceled » :
     * elle fait partie de l'historique des paiements, gardé pour la comptabilité.
     * Le changement de statut est enregistré au flush de l'appelant.
     *
     * @throws SubscriptionCancellationException si Stripe n'a pas pu arrêter un abonnement
     */
    public function stopSubscriptions(User $user): void
    {
        $subscriptions = $this->entityManager->getRepository(Subscription::class)->findBy(['user' => $user]);

        foreach ($subscriptions as $subscription) {
            if (in_array($subscription->getStatus(), self::ENDED_SUBSCRIPTION_STATUSES, true)) {
                continue;
            }

            try {
                $this->stripeService->cancelSubscription($subscription->getStripeSubscriptionId());
            } catch (StripeException $e) {
                $this->logger->error('Suppression de compte bloquée : abonnement non arrêté chez Stripe.', [
                    'user_id'                => $user->getId(),
                    'stripe_subscription_id' => $subscription->getStripeSubscriptionId(),
                    'error'                  => $e->getMessage(),
                ]);

                throw new SubscriptionCancellationException($e);
            }

            $subscription->setStatus('canceled')->setCanceledAt(new \DateTime());
        }
    }

    /**
     * Efface les données personnelles du compte (voir l'en-tête de la classe).
     *
     * À appeler dans une transaction : les suppressions en masse (notifications,
     * favoris…) partent tout de suite en base, le reste au flush de l'appelant.
     * Les fichiers (photo, logo) ne sont PAS supprimés ici : la méthode renvoie
     * leurs chemins, à passer à deleteFiles() une fois la transaction validée.
     * Sinon, une transaction annulée laisserait un profil pointant vers une
     * photo déjà effacée.
     *
     * Sans effet sur ce qui est déjà effacé : on peut la rappeler sans risque.
     *
     * @return list<string> chemins des fichiers à supprimer après la transaction
     */
    public function erasePersonalData(User $user): array
    {
        $files = [];

        // ── Compte ────────────────────────────────────────────────────────────
        $user->setFirstName(null)
            ->setLastName(null)
            ->setLookingFor(null)
            ->setLookingForOther(null)
            ->setResetTokenHash(null)
            ->setResetTokenExpiresAt(null);

        // ── Profil artiste ────────────────────────────────────────────────────
        // Le nom d'affichage ne peut pas rester vide (colonne obligatoire) :
        // il prend le même texte que le nom public d'un compte supprimé.
        $artistProfile = $user->getArtistProfile();
        if ($artistProfile !== null) {
            $files[] = $artistProfile->getAvatarPath();
            $artistProfile->setDisplayName(User::DELETED_ACCOUNT_NAME)
                ->setBio(null)
                ->setLocation(null)
                ->setWebsiteUrl(null)
                ->setPortfolioUrl(null)
                ->setSocialLinks(null)
                ->setAvatarPath(null);
        }

        // ── Profil de structure ───────────────────────────────────────────────
        // Même règle pour le nom de la structure, qui reste affiché sur les
        // ressources qu'elle a publiées : elles apparaissent sous « Compte supprimé ».
        $organizationProfile = $user->getOrganizationProfile();
        if ($organizationProfile !== null) {
            $files[] = $organizationProfile->getLogoPath();
            $organizationProfile->setName(User::DELETED_ACCOUNT_NAME)
                ->setSiret(null)
                ->setDescription(null)
                ->setWebsiteUrl(null)
                ->setContactEmail(null)
                ->setLocation(null)
                ->setLogoPath(null);
        }

        // ── Ce qui ne servait qu'à la personne ────────────────────────────────
        $this->deleteAllOf($user, Notification::class, 'recipient');
        $this->deleteAllOf($user, ResourceFavorite::class, 'user');
        $this->deleteAllOf($user, ResourceAlert::class, 'user');
        $this->deleteAllOf($user, MatchConsultation::class, 'user');

        // Propositions de formation : adressées à l'équipe, elles contiennent une
        // mini-bio et un lien de portfolio. On ne peut plus recontacter la personne :
        // elles n'ont plus d'usage. (La cascade prévue sur la clé étrangère ne joue
        // pas : la ligne du compte n'est jamais supprimée, seulement anonymisée.)
        $this->deleteAllOf($user, CourseProposal::class, 'proposedBy');

        // Inscriptions aux lives à venir : la personne ne viendra plus, et l'on
        // n'envoie pas de rappel à un compte supprimé. Celles des lives passés
        // restent comptées (nombre de participants).
        $this->entityManager->createQuery(
            'DELETE FROM ' . LiveAttendee::class . ' a
             WHERE a.user = :user
               AND IDENTITY(a.live) IN (SELECT l.id FROM ' . Live::class . ' l WHERE l.scheduledAt > :now)'
        )
            ->setParameter('user', $user)
            ->setParameter('now', new \DateTime())
            ->execute();

        // ── Son nom chez les autres ───────────────────────────────────────────
        $this->forgetNameInOthersNotifications($user);

        return array_values(array_filter($files, static fn (?string $path): bool => $path !== null && $path !== ''));
    }

    /**
     * Supprime du disque les fichiers renvoyés par erasePersonalData().
     *
     * Le chemin vient de la base : on vérifie qu'il reste dans le dossier des
     * photos ou des logos, pour ne jamais supprimer un autre fichier du serveur.
     *
     * @param list<string> $relativePaths chemins relatifs à public/ (ex : « uploads/avatars/x.jpg »)
     */
    public function deleteFiles(array $relativePaths): void
    {
        foreach ($relativePaths as $relativePath) {
            $allowed = str_starts_with($relativePath, 'uploads/avatars/')
                || str_starts_with($relativePath, 'uploads/logos/');

            if (!$allowed || str_contains($relativePath, '..')) {
                $this->logger->warning('Suppression de compte : chemin de fichier inattendu, laissé en place.', [
                    'path' => $relativePath,
                ]);
                continue;
            }

            $fullPath = $this->projectDir . '/public/' . $relativePath;
            if (is_file($fullPath)) {
                unlink($fullPath);
            }
        }
    }

    /**
     * Supprime toutes les lignes d'une entité qui appartiennent à la personne.
     *
     * @param class-string $entityClass
     */
    private function deleteAllOf(User $user, string $entityClass, string $userField): void
    {
        $this->entityManager->createQuery(
            sprintf('DELETE FROM %s e WHERE e.%s = :user', $entityClass, $userField)
        )
            ->setParameter('user', $user)
            ->execute();
    }

    /**
     * Retire le nom de la personne des notifications reçues par les autres.
     *
     * Messages : une conversation n'a que deux participants. Dans les
     * conversations de la personne, une notification « nouveau message » reçue
     * par l'autre vient donc forcément d'elle. On vide ses données : la page des
     * notifications affiche alors « Vous avez reçu un nouveau message privé. »
     *
     * Forum : avant le 21/12/2026, les notifications « nouvelle réponse »
     * gardaient le début de l'e-mail de l'auteur de la réponse (replyAuthorEmail),
     * jamais affiché. On le retire des sujets où la personne a répondu, en
     * gardant le titre du sujet, qui sert au texte de la notification.
     */
    private function forgetNameInOthersNotifications(User $user): void
    {
        $conversationIds = [];
        foreach ($this->conversationRepository->findByUser($user) as $conversation) {
            $conversationIds[] = $conversation->getId();
        }

        if ($conversationIds !== []) {
            $this->entityManager->createQuery(
                'UPDATE ' . Notification::class . ' n SET n.data = NULL
                 WHERE n.type = :type
                   AND n.relatedEntityType = :entityType
                   AND n.relatedEntityId IN (:ids)
                   AND n.recipient <> :user'
            )
                ->setParameter('type', NotificationType::NewMessage)
                ->setParameter('entityType', 'conversation')
                ->setParameter('ids', $conversationIds)
                ->setParameter('user', $user)
                ->execute();
        }

        $threadIds = $this->entityManager->createQuery(
            'SELECT DISTINCT IDENTITY(r.thread) FROM ' . ForumReply::class . ' r WHERE r.author = :user'
        )
            ->setParameter('user', $user)
            ->getSingleColumnResult();

        if ($threadIds === []) {
            return;
        }

        $notifications = $this->entityManager->getRepository(Notification::class)->findBy([
            'type'              => NotificationType::NewReply,
            'relatedEntityType' => 'forum_thread',
            'relatedEntityId'   => array_map('intval', $threadIds),
        ]);

        foreach ($notifications as $notification) {
            $data = $notification->getData() ?? [];
            unset($data['replyAuthorEmail'], $data['replyAuthorName']);
            $notification->setData($data === [] ? null : $data);
        }
    }
}
