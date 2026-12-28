<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CourseProposal;
use App\Entity\CreatorPayoutProfile;
use App\Entity\ForumReply;
use App\Entity\Live;
use App\Entity\LiveAttendee;
use App\Entity\MatchConsultation;
use App\Entity\Notification;
use App\Entity\OpportunityApplication;
use App\Entity\ResourceAlert;
use App\Entity\ResourceFavorite;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\NotificationType;
use App\Exception\SubscriptionCancellationException;
use App\Repository\ConversationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Parameter;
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
 *       de mot de passe oublié, la date de sa dernière connexion ;
 *     - le profil artiste : nom affiché (remplacé par « Compte supprimé »), bio,
 *       ville, liens, fichier photo ;
 *     - le profil de structure : nom (remplacé par « Compte supprimé »), SIRET,
 *       description, site, e-mail de contact, ville, fichier logo ; pour une
 *       demande de compte structure pas encore validée, ses dates d'envoi et de
 *       refus (OrganizationProfileService::anonymizeProfile(), ADR-0044) ;
 *     - le choix « Structure » fait à l'inscription (ADR-0044) ;
 *     - ce qui ne servait qu'à elle : notifications reçues, favoris, alerte,
 *       historique de matching, inscriptions aux lives à venir, candidatures de
 *       « Mon atelier » avec leurs notes (ADR-0040) ;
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
    public const ENDED_SUBSCRIPTION_STATUSES = ['canceled', 'incomplete_expired'];

    /**
     * Ce qui ne servait qu'à la personne, supprimé entièrement.
     * Entité => [champ qui désigne la personne, libellé pour la commande de nettoyage].
     *
     * Propositions de formation : adressées à l'équipe, elles contiennent une
     * mini-bio et un lien de portfolio ; on ne peut plus recontacter la personne.
     * (La cascade prévue sur leur clé étrangère ne joue pas : la ligne du compte
     * n'est jamais supprimée, seulement anonymisée.)
     *
     * Candidatures de « Mon atelier » (ADR-0040) : notes, échéances, candidatures
     * extérieures. Le compteur public « N artistes intéressés » baisse d'autant.
     * La migration de l'atelier a recopié les favoris de TOUS les comptes, y compris
     * ceux déjà supprimés : la commande app:rgpd:effacer-comptes-supprimes les voit
     * donc aussi (remainingPersonalData()).
     */
    private const OWN_DATA = [
        Notification::class           => ['recipient', 'notification(s) reçue(s)'],
        ResourceFavorite::class       => ['user', 'favori(s)'],
        ResourceAlert::class          => ['user', 'alerte ressources'],
        MatchConsultation::class      => ['user', 'consultation(s) de matchs'],
        CourseProposal::class         => ['proposedBy', 'proposition(s) de formation'],
        OpportunityApplication::class => ['user', 'candidature(s) de Mon atelier'],
    ];

    /**
     * Inscriptions de la personne aux lives qui n'ont pas encore eu lieu (DQL,
     * alias « a » pour LiveAttendee). La personne ne viendra plus, et l'on
     * n'envoie pas de rappel à un compte supprimé. Celles des lives passés
     * restent comptées (nombre de participants).
     */
    private const UPCOMING_LIVE_REGISTRATIONS =
        'a.user = :user AND IDENTITY(a.live) IN (SELECT l.id FROM ' . Live::class . ' l WHERE l.scheduledAt > :now)';

    /**
     * Notifications « nouveau message » reçues par les autres dans les
     * conversations de la personne (DQL, alias « n »). Une conversation n'a que
     * deux participants : ces notifications viennent donc forcément d'elle.
     */
    private const OTHERS_MESSAGE_NOTIFICATIONS =
        'n.type = :type AND n.relatedEntityType = :entityType AND n.relatedEntityId IN (:ids)
         AND n.recipient <> :user AND n.data IS NOT NULL';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ConversationRepository $conversationRepository,
        private readonly StripeService $stripeService,
        private readonly LoggerInterface $logger,
        // Profil de structure (ADR-0044) : ses règles d'effacement en place
        // (anonymizeProfile()) sont écrites une seule fois, dans son service.
        private readonly OrganizationProfileService $organizationProfileService,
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
        foreach ($this->runningSubscriptions($user) as $subscription) {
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
            ->setResetTokenExpiresAt(null)
            // Dernière connexion et e-mail « compte inactif » (ADR-0042) : ne
            // servent plus à rien une fois le compte supprimé.
            ->setLastLoginAt(null)
            ->setInactivityWarningSentAt(null)
            // Choix « Structure » fait à l'inscription (ADR-0044) : effacé même
            // sans profil de structure (demande pas encore envoyée).
            ->setStructureRequestedAt(null);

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
        // Effacé EN PLACE par OrganizationProfileService::anonymizeProfile()
        // (ADR-0044) : SIRET, description, site, e-mail de contact, ville et logo
        // vidés ; une demande pas encore validée perd ses dates et sort de la liste
        // de l'équipe. Jamais supprimé : la cascade supprimerait la ligne users.
        // La méthode renvoie le chemin du logo, supprimé après la transaction.
        $organizationProfile = $user->getOrganizationProfile();
        if ($organizationProfile !== null) {
            $files[] = $this->organizationProfileService->anonymizeProfile($organizationProfile);
        }

        // ── Ce qui ne servait qu'à la personne (voir OWN_DATA) ────────────────
        foreach (self::OWN_DATA as $entityClass => [$userField]) {
            $this->deleteAllOf($user, $entityClass, $userField);
        }

        $this->entityManager->createQuery(
            'DELETE FROM ' . LiveAttendee::class . ' a WHERE ' . self::UPCOMING_LIVE_REGISTRATIONS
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
     * Ce qu'un compte déjà supprimé garde encore comme données personnelles.
     *
     * Sert à la commande app:rgpd:effacer-comptes-supprimes : les comptes supprimés
     * avant le 21/12/2026 n'ont été qu'anonymisés (e-mail, mot de passe, données
     * bancaires), sans l'effacement d'erasePersonalData(). Ne modifie rien.
     *
     * Reprend point par point erasePersonalData() et stopSubscriptions() : ce qui
     * est ajouté à l'une doit l'être ici aussi.
     *
     * @return list<string> ce qui reste, en clair (« prénom ou nom », « 3 favori(s) »…) ;
     *                      vide s'il n'y a plus rien à effacer
     */
    public function remainingPersonalData(User $user): array
    {
        $remaining = [];

        if ($user->getFirstName() !== null || $user->getLastName() !== null) {
            $remaining[] = 'prénom ou nom';
        }
        if ($user->getLookingFor() !== null || $user->getLookingForOther() !== null) {
            $remaining[] = 'réponses « ce que je cherche »';
        }
        if ($user->getResetTokenHash() !== null) {
            $remaining[] = 'lien de mot de passe oublié';
        }
        if ($user->getLastLoginAt() !== null || $user->getInactivityWarningSentAt() !== null) {
            $remaining[] = 'date de dernière connexion';
        }
        if ($user->getStructureRequestedAt() !== null) {
            $remaining[] = 'choix « Structure » à l\'inscription';
        }

        $artistProfile = $user->getArtistProfile();
        if ($artistProfile !== null && (
            $artistProfile->getDisplayName() !== User::DELETED_ACCOUNT_NAME
            || $artistProfile->getBio() !== null
            || $artistProfile->getLocation() !== null
            || $artistProfile->getWebsiteUrl() !== null
            || $artistProfile->getPortfolioUrl() !== null
            || $artistProfile->getSocialLinks() !== null
            || $artistProfile->getAvatarPath() !== null
        )) {
            $remaining[] = 'profil artiste (nom, bio, photo, liens…)';
        }

        // Mêmes règles qu'OrganizationProfileService::anonymizeProfile().
        $organizationProfile = $user->getOrganizationProfile();
        if ($organizationProfile !== null && (
            $organizationProfile->getName() !== User::DELETED_ACCOUNT_NAME
            || $organizationProfile->getSiret() !== null
            || $organizationProfile->getDescription() !== null
            || $organizationProfile->getWebsiteUrl() !== null
            || $organizationProfile->getContactEmail() !== null
            || $organizationProfile->getLocation() !== null
            || $organizationProfile->getLogoPath() !== null
            // Demande pas encore validée : ses dates d'envoi et de refus (ADR-0044).
            || (!$organizationProfile->isStructurePartner() && (
                $organizationProfile->getStructureApplicationAt() !== null
                || $organizationProfile->getStructureRejectedAt() !== null
            ))
        )) {
            $remaining[] = 'profil structure (nom, SIRET, contact, logo…)';
        }

        if ($this->entityManager->getRepository(CreatorPayoutProfile::class)->count(['user' => $user]) > 0) {
            $remaining[] = 'coordonnées bancaires de versement';
        }

        foreach (self::OWN_DATA as $entityClass => [$userField, $label]) {
            $count = $this->entityManager->getRepository($entityClass)->count([$userField => $user]);
            if ($count > 0) {
                $remaining[] = sprintf('%d %s', $count, $label);
            }
        }

        $upcomingLives = (int) $this->entityManager->createQuery(
            'SELECT COUNT(a) FROM ' . LiveAttendee::class . ' a WHERE ' . self::UPCOMING_LIVE_REGISTRATIONS
        )
            ->setParameter('user', $user)
            ->setParameter('now', new \DateTime())
            ->getSingleScalarResult();
        if ($upcomingLives > 0) {
            $remaining[] = sprintf('%d inscription(s) à des lives à venir', $upcomingLives);
        }

        $namedNotifications = count($this->forumNotificationsNamingAuthor($user));
        $conversationIds = $this->conversationIdsOf($user);
        if ($conversationIds !== []) {
            $namedNotifications += (int) $this->entityManager->createQuery(
                'SELECT COUNT(n) FROM ' . Notification::class . ' n WHERE ' . self::OTHERS_MESSAGE_NOTIFICATIONS
            )
                ->setParameters($this->othersMessageNotificationsParameters($user, $conversationIds))
                ->getSingleScalarResult();
        }
        if ($namedNotifications > 0) {
            $remaining[] = sprintf('son nom dans %d notification(s) d\'autres membres', $namedNotifications);
        }

        $runningSubscriptions = count($this->runningSubscriptions($user));
        if ($runningSubscriptions > 0) {
            $remaining[] = sprintf('%d abonnement(s) encore en cours chez Stripe', $runningSubscriptions);
        }

        return $remaining;
    }

    /**
     * La personne a-t-elle un abonnement qui peut encore donner lieu à un
     * prélèvement ? Un tel compte n'est jamais compté comme inactif
     * (InactiveAccountService, ADR-0042) : la personne paie pour Bazaart.
     */
    public function hasRunningSubscription(User $user): bool
    {
        return $this->runningSubscriptions($user) !== [];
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
     * Abonnements de la personne qui peuvent encore donner lieu à un prélèvement.
     *
     * @return list<Subscription>
     */
    private function runningSubscriptions(User $user): array
    {
        $subscriptions = $this->entityManager->getRepository(Subscription::class)->findBy(['user' => $user]);

        return array_values(array_filter(
            $subscriptions,
            static fn (Subscription $subscription): bool
                => !in_array($subscription->getStatus(), self::ENDED_SUBSCRIPTION_STATUSES, true),
        ));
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
        $conversationIds = $this->conversationIdsOf($user);
        if ($conversationIds !== []) {
            $this->entityManager->createQuery(
                'UPDATE ' . Notification::class . ' n SET n.data = NULL WHERE ' . self::OTHERS_MESSAGE_NOTIFICATIONS
            )
                ->setParameters($this->othersMessageNotificationsParameters($user, $conversationIds))
                ->execute();
        }

        foreach ($this->forumNotificationsNamingAuthor($user) as $notification) {
            $data = $notification->getData() ?? [];
            unset($data['replyAuthorEmail'], $data['replyAuthorName']);
            $notification->setData($data === [] ? null : $data);
        }
    }

    /**
     * Identifiants des conversations de la personne.
     *
     * @return list<int>
     */
    private function conversationIdsOf(User $user): array
    {
        $ids = [];
        foreach ($this->conversationRepository->findByUser($user) as $conversation) {
            $id = $conversation->getId();
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Paramètres de la condition OTHERS_MESSAGE_NOTIFICATIONS.
     *
     * @param list<int> $conversationIds
     *
     * @return ArrayCollection<int, Parameter>
     */
    private function othersMessageNotificationsParameters(User $user, array $conversationIds): ArrayCollection
    {
        return new ArrayCollection([
            new Parameter('type', NotificationType::NewMessage),
            new Parameter('entityType', 'conversation'),
            new Parameter('ids', $conversationIds),
            new Parameter('user', $user),
        ]);
    }

    /**
     * Notifications « nouvelle réponse » qui gardent encore le nom ou le début de
     * l'e-mail d'un auteur de réponse, sur les sujets où la personne a répondu.
     *
     * Avant le 21/12/2026, ces notifications gardaient le début de l'e-mail de
     * l'auteur de la réponse (replyAuthorEmail), jamais affiché. On ne garde que
     * le titre du sujet, qui sert au texte de la notification.
     *
     * @return list<Notification>
     */
    private function forumNotificationsNamingAuthor(User $user): array
    {
        $threadIds = $this->entityManager->createQuery(
            'SELECT DISTINCT IDENTITY(r.thread) FROM ' . ForumReply::class . ' r WHERE r.author = :user'
        )
            ->setParameter('user', $user)
            ->getSingleColumnResult();

        if ($threadIds === []) {
            return [];
        }

        $notifications = $this->entityManager->getRepository(Notification::class)->findBy([
            'type'              => NotificationType::NewReply,
            'relatedEntityType' => 'forum_thread',
            'relatedEntityId'   => array_map('intval', $threadIds),
        ]);

        return array_values(array_filter(
            $notifications,
            static fn (Notification $notification): bool => isset($notification->getData()['replyAuthorEmail'])
                || isset($notification->getData()['replyAuthorName']),
        ));
    }
}
