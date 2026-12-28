<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Discipline;
use App\Entity\ResourceType;
use App\Entity\User;
use App\Exception\SubscriptionCancellationException;
use App\Repository\CommentRepository;
use App\Repository\CourseEnrollmentRepository;
use App\Repository\CoursePaymentRepository;
use App\Repository\CourseProposalRepository;
use App\Repository\CreatorPayoutProfileRepository;
use App\Repository\ForumReactionRepository;
use App\Repository\ForumReplyRepository;
use App\Repository\ForumThreadRepository;
use App\Repository\LessonProgressRepository;
use App\Repository\LiveAttendeeRepository;
use App\Repository\MatchConsultationRepository;
use App\Repository\MessageRepository;
use App\Repository\NotificationRepository;
use App\Repository\OpportunityApplicationRepository;
use App\Repository\PostLikeRepository;
use App\Repository\PostRepository;
use App\Repository\ResourceAlertRepository;
use App\Repository\ResourceFavoriteRepository;
use App\Repository\ResourceRepository;
use App\Repository\SubscriptionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * RgpdService — gestion des droits RGPD des utilisateurs.
 *
 * Ce service centralise TOUTE la logique RGPD (conformément à la règle du projet :
 * "pas de logique métier dans les controllers"). Il expose deux opérations :
 *
 *   1. exportUserData(User) → array
 *      Collecte toutes les données personnelles de l'utilisateur depuis les différents
 *      repositories et les agrège dans un tableau structuré prêt à être sérialisé en JSON.
 *      Principe RGPD : droit d'accès (art. 15) + droit à la portabilité (art. 20).
 *
 *   2. anonymizeUser(User) → void
 *      Anonymise le compte sans le supprimer pour préserver l'intégrité référentielle.
 *      Principe RGPD : droit à l'effacement (art. 17).
 *      Les posts, ressources et messages restent en BDD mais ne sont plus rattachés
 *      à une identité réelle — seul un pseudonyme anonyme subsiste.
 *
 * Pourquoi anonymiser plutôt que supprimer ?
 *   La suppression brutale d'un utilisateur provoquerait des violations de contrainte
 *   de clé étrangère dans les tables (posts, resources, messages, forum_threads...).
 *   L'anonymisation préserve la cohérence des données tout en effaçant l'identité
 *   de la personne, ce qui satisfait pleinement l'article 17 du RGPD.
 *
 * Cas particulier — CreatorPayoutProfile (données bancaires + pièce d'identité) :
 *   Contrairement aux posts ou ressources, les données bancaires (IBAN, BIC, SIRET)
 *   et la pièce d'identité n'ont AUCUNE utilité après l'anonymisation d'un compte.
 *   Il n'y a pas de raison légitime de les conserver (RGPD art. 5 — minimisation des données).
 *   On les SUPPRIME donc (entité Doctrine + fichier physique) dans anonymizeUser().
 *
 *   Pourquoi la cascade ON DELETE ne suffit pas ici ?
 *   La cascade `onDelete: 'CASCADE'` de la FK `creator_payout_profiles.user_id` ne se
 *   déclenche que lors d'un DELETE SQL sur la ligne `users`. Or l'anonymisation ne
 *   supprime PAS la ligne utilisateur — elle la modifie (UPDATE). La cascade est donc
 *   inopérante dans ce cas, et la suppression doit être faite explicitement ici.
 *
 * Cas particulier — OrganizationProfile (profil de structure, ADR-0046) :
 *   L'inscription « Structure » est ouverte au public : nom, SIRET, contacts et logo
 *   d'une structure sont des données à effacer. Le profil est effacé EN PLACE
 *   (AccountErasureService::erasePersonalData(), qui s'appuie sur
 *   OrganizationProfileService::anonymizeProfile()), jamais supprimé : la cascade
 *   Doctrine `remove` de OrganizationProfile::$user (et l'orphanRemoval de
 *   User::$organizationProfile) supprimerait aussi la ligne `users`. Le fichier du logo
 *   est effacé du disque APRÈS la transaction.
 */
class RgpdService
{
    /**
     * Injection par constructeur (convention projet : pas de setters, pas de propriétés publiques).
     *
     * On injecte tous les repositories dont on a besoin pour l'export et l'anonymisation.
     * EntityManagerInterface est nécessaire pour l'anonymisation (remove + flush).
     * UserPasswordHasherInterface permet de générer un hash de mot de passe aléatoire
     * lors de l'anonymisation (le compte devient inutilisable).
     *
     * Nouveaux services ajoutés (conformité RGPD — ADR-0027 Lot 1) :
     *   - CreatorPayoutProfileRepository : retrouver le profil de versement de l'utilisateur
     *   - CreatorDocumentStorage : supprimer le fichier de pièce d'identité sur le disque
     *
     * Ajoutés pour un export complet (droit d'accès, art. 15) : commentaires,
     * « j'aime », réactions forum, favoris, alerte ressources, abonnements,
     * paiements et propositions de formation, cartes vues dans le matching.
     *
     * Ajouté pour « Mon atelier » (ADR-0040) :
     *   - OpportunityApplicationRepository : exporter les candidatures de l'artiste.
     *     Leur effacement, comme celui du profil de structure et de la demande de
     *     compte structure (ADR-0046), est fait par AccountErasureService.
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        // Note : ArtistProfileRepository supprimé — le profil artiste est accessible
        // via la relation lazy $user->getArtistProfile(), pas besoin d'un repository.
        private readonly ResourceRepository $resourceRepository,
        private readonly PostRepository $postRepository,
        private readonly MessageRepository $messageRepository,
        private readonly ForumThreadRepository $forumThreadRepository,
        private readonly ForumReplyRepository $forumReplyRepository,
        private readonly NotificationRepository $notificationRepository,
        private readonly LiveAttendeeRepository $liveAttendeeRepository,
        // Repositories formation — ajoutés pour l'export RGPD (droit à la portabilité)
        private readonly CourseEnrollmentRepository $courseEnrollmentRepository,
        private readonly LessonProgressRepository $lessonProgressRepository,
        // Versements créateur — ajoutés pour la suppression RGPD (ADR-0027)
        // Ces données (IBAN, SIRET, pièce d'identité) doivent être effacées à l'anonymisation.
        private readonly CreatorPayoutProfileRepository $creatorPayoutProfileRepository,
        private readonly CreatorDocumentStorage $creatorDocumentStorage,
        // Export complet — données qui manquaient jusqu'ici dans le fichier JSON.
        private readonly CommentRepository $commentRepository,
        private readonly PostLikeRepository $postLikeRepository,
        private readonly ForumReactionRepository $forumReactionRepository,
        private readonly ResourceFavoriteRepository $resourceFavoriteRepository,
        private readonly ResourceAlertRepository $resourceAlertRepository,
        private readonly MatchConsultationRepository $matchConsultationRepository,
        private readonly SubscriptionRepository $subscriptionRepository,
        private readonly CoursePaymentRepository $coursePaymentRepository,
        private readonly CourseProposalRepository $courseProposalRepository,
        // Suppression de compte : effacement des données personnelles (ADR-0041),
        // y compris les candidatures de l'atelier et le profil de structure.
        private readonly AccountErasureService $accountErasureService,
        // « Mon atelier » (ADR-0040) : candidatures, notes et échéances de l'artiste
        // (export ; l'effacement est fait par AccountErasureService).
        private readonly OpportunityApplicationRepository $applicationRepository,
    ) {}

    /**
     * Exporte toutes les données personnelles d'un utilisateur.
     *
     * Ce tableau sera sérialisé en JSON et téléchargé par l'utilisateur.
     * Il couvre l'ensemble des données collectées par Bazaart conformément
     * à l'article 20 du RGPD (droit à la portabilité).
     *
     * Chaque section est optionnelle (null si aucune donnée associée).
     * Les dates sont formatées en ISO 8601 (norme internationale).
     *
     * @return array<string, mixed> Structure exportable en JSON
     */
    public function exportUserData(User $user): array
    {
        $profile = $user->getArtistProfile();

        // ── Profil artiste ─────────────────────────────────────────────────────
        // L'ArtistProfile est accessible via la relation ORM (déjà chargé).
        // On n'injecte pas ArtistProfileRepository ici car la relation lazy est suffisante.
        $artistProfileData = null;
        if ($profile !== null) {
            // ArtistProfile n'a pas de champs city/country/instagram séparés :
            // la localisation est dans getLocation() (champ texte libre)
            // et les réseaux sociaux dans getSocialLinks() (JSON / tableau).
            $artistProfileData = [
                'displayName'  => $profile->getDisplayName(),
                'bio'          => $profile->getBio(),
                'location'     => $profile->getLocation(),
                'websiteUrl'   => $profile->getWebsiteUrl(),
                'portfolioUrl' => $profile->getPortfolioUrl(),
                'socialLinks'  => $profile->getSocialLinks(),
                'avatarPath'   => $profile->getAvatarPath(),
                'disciplines'  => $profile->getDisciplines()
                    ->map(static fn (Discipline $discipline): string => $discipline->getName())
                    ->getValues(),
                'legalStatus'  => $profile->getLegalStatus()?->value,
                'createdAt'    => $profile->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'updatedAt'    => $profile->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Profil organisation et demande de compte structure ─────────────────
        // Absent de l'export jusqu'ici, alors que la personne y a saisi le nom de
        // sa structure, un e-mail de contact, un SIRET, un logo...
        // On n'exporte pas l'administrateur qui a validé le compte Structure :
        // c'est une donnée sur un membre de l'équipe, pas sur la personne.
        // ADR-0046 : le type de structure est exporté par son libellé
        // (« Association »…), lisible par la personne, et l'état de la demande par
        // ses dates (envoi, refus, validation). null si le compte n'a pas de profil.
        $organizationData = null;
        $organization = $user->getOrganizationProfile();
        if ($organization !== null) {
            $organizationData = [
                'name'                   => $organization->getName(),
                'structureType'          => $organization->getStructureType()?->label(),
                'siret'                  => $organization->getSiret(),
                'description'            => $organization->getDescription(),
                'websiteUrl'             => $organization->getWebsiteUrl(),
                'contactEmail'           => $organization->getContactEmail(),
                'location'               => $organization->getLocation(),
                'logoPath'               => $organization->getLogoPath(),
                'isVerified'             => $organization->isVerified(),
                'isStructurePartner'     => $organization->isStructurePartner(),
                'structureApplicationAt' => $organization->getStructureApplicationAt()?->format(\DateTimeInterface::ATOM),
                'structureRejectedAt'    => $organization->getStructureRejectedAt()?->format(\DateTimeInterface::ATOM),
                'structureActivatedAt'   => $organization->getStructureActivatedAt()?->format(\DateTimeInterface::ATOM),
                'createdAt'              => $organization->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'updatedAt'              => $organization->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Ressources soumises ────────────────────────────────────────────────
        // On cherche les ressources soumises par cet utilisateur en tant qu'artiste.
        // La méthode findBySubmitter() est définie dans ResourceRepository.
        $resourcesData = [];
        foreach ($this->resourceRepository->findBy(['submittedBy' => $user]) as $resource) {
            $resourcesData[] = [
                'id'        => $resource->getId(),
                'title'     => $resource->getTitle(),
                'status'    => $resource->getStatus()?->value,
                'createdAt' => $resource->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Ressources mises en favori ─────────────────────────────────────────
        // findFavoritesByUser() charge les ressources dans la même requête.
        // Depuis « Mon atelier » (ADR-0040), un favori est une candidature « À
        // étudier » (rubrique atelier_candidatures) : cette table n'est plus écrite,
        // elle garde la sauvegarde de la reprise. Elle contient encore des données
        // de la personne, donc elle reste dans l'export tant qu'elle existe.
        $favoritesData = [];
        foreach ($this->resourceFavoriteRepository->findFavoritesByUser($user) as $favorite) {
            $favoritesData[] = [
                'resourceId'    => $favorite->getResource()->getId(),
                'resourceTitle' => $favorite->getResource()->getTitle(),
                'createdAt'     => $favorite->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Alerte « nouvelles ressources » ────────────────────────────────────
        // Une seule alerte par personne, avec ses filtres (disciplines, types).
        $alertData = null;
        $alert = $this->resourceAlertRepository->findByUser($user);
        if ($alert !== null) {
            $alertData = [
                'notifyOnNewResource' => $alert->isNotifyOnNewResource(),
                'frequency'           => $alert->getFrequency()->value,
                'disciplines'         => $alert->getFilterDisciplines()
                    ->map(static fn (Discipline $discipline): string => $discipline->getName())
                    ->getValues(),
                'resourceTypes'       => $alert->getFilterResourceTypes()
                    ->map(static fn (ResourceType $type): string => $type->getName())
                    ->getValues(),
                'createdAt'           => $alert->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'updatedAt'           => $alert->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Cartes vues dans le matching ───────────────────────────────────────
        // Chaque carte affichée est enregistrée (compteur de la formule gratuite).
        // Si la ressource a été supprimée depuis, resourceId et resourceTitle valent null.
        $matchingViewsData = [];
        foreach ($this->matchConsultationRepository->findBy(['user' => $user]) as $consultation) {
            $matchingViewsData[] = [
                'resourceId'    => $consultation->getResource()?->getId(),
                'resourceTitle' => $consultation->getResource()?->getTitle(),
                'viewedAt'      => $consultation->getViewedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Posts communautaires ───────────────────────────────────────────────
        $postsData = [];
        foreach ($this->postRepository->findBy(['author' => $user]) as $post) {
            $postsData[] = [
                'id'        => $post->getId(),
                'content'   => $post->getContent(),
                'createdAt' => $post->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Commentaires sous les posts ────────────────────────────────────────
        $commentsData = [];
        foreach ($this->commentRepository->findBy(['author' => $user]) as $comment) {
            $commentsData[] = [
                'id'        => $comment->getId(),
                'postId'    => $comment->getPost()->getId(),
                'content'   => $comment->getContent(),
                'createdAt' => $comment->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── « J'aime » donnés aux posts ────────────────────────────────────────
        $postLikesData = [];
        foreach ($this->postLikeRepository->findBy(['user' => $user]) as $like) {
            $postLikesData[] = [
                'postId'    => $like->getPost()->getId(),
                'createdAt' => $like->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Messages privés envoyés ────────────────────────────────────────────
        // On récupère les messages dont l'auteur est cet utilisateur.
        $messagesData = [];
        foreach ($this->messageRepository->findBy(['author' => $user]) as $msg) {
            $messagesData[] = [
                'id'             => $msg->getId(),
                'content'        => $msg->getContent(),
                'conversationId' => $msg->getConversation()?->getId(),
                // Message utilise getCreatedAt() (lifecycle callback) et non getSentAt()
                'sentAt'         => $msg->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Threads forum créés ────────────────────────────────────────────────
        $threadsData = [];
        foreach ($this->forumThreadRepository->findBy(['author' => $user]) as $thread) {
            $threadsData[] = [
                'id'        => $thread->getId(),
                'title'     => $thread->getTitle(),
                'createdAt' => $thread->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Réponses forum ─────────────────────────────────────────────────────
        $repliesData = [];
        foreach ($this->forumReplyRepository->findBy(['author' => $user]) as $reply) {
            $repliesData[] = [
                'id'        => $reply->getId(),
                'content'   => $reply->getContent(),
                'threadId'  => $reply->getThread()?->getId(),
                'createdAt' => $reply->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Réactions sur le forum ─────────────────────────────────────────────
        // Une réaction porte soit sur un sujet, soit sur une réponse (l'autre vaut null).
        $forumReactionsData = [];
        foreach ($this->forumReactionRepository->findBy(['user' => $user]) as $reaction) {
            $forumReactionsData[] = [
                'type'      => $reaction->getType()->value,
                'threadId'  => $reaction->getThread()?->getId(),
                'replyId'   => $reaction->getReply()?->getId(),
                'createdAt' => $reaction->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Notifications reçues ───────────────────────────────────────────────
        $notifData = [];
        foreach ($this->notificationRepository->findBy(['recipient' => $user]) as $notif) {
            $notifData[] = [
                'id'        => $notif->getId(),
                'type'      => $notif->getType()?->value,
                'isRead'    => $notif->isRead(),
                'createdAt' => $notif->getCreatedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Inscriptions aux lives ─────────────────────────────────────────────
        $livesData = [];
        foreach ($this->liveAttendeeRepository->findBy(['user' => $user]) as $attendee) {
            $livesData[] = [
                'liveId'       => $attendee->getLive()?->getId(),
                'liveTitle'    => $attendee->getLive()?->getTitle(),
                'registeredAt' => $attendee->getRegisteredAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Inscriptions aux formations ────────────────────────────────────────
        // Droit à la portabilité (RGPD art. 20) : inclure les données de formation
        // car elles révèlent des comportements d'apprentissage de l'utilisateur.
        // On utilise findByUserWithCourse() pour charger Course en une seule requête
        // (évite N+1 sur le titre de la formation).
        //
        // IMPORTANT : on charge les inscriptions UNE SEULE FOIS dans $enrollments
        // et on réutilise ce tableau pour les deux boucles (enrollmentsData + lessonProgressData).
        // Sans cette mise en cache locale, findByUserWithCourse() serait appelé deux fois
        // → deux requêtes SQL identiques pour le même résultat.
        $enrollments = $this->courseEnrollmentRepository->findByUserWithCourse($user);

        $enrollmentsData = [];
        foreach ($enrollments as $enrollment) {
            $enrollmentsData[] = [
                'courseId'        => $enrollment->getCourse()->getId(),
                'courseTitle'     => $enrollment->getCourse()->getTitle(),
                'enrolledAt'      => $enrollment->getEnrolledAt()->format(\DateTimeInterface::ATOM),
                'progressPercent' => $enrollment->getProgressPercent(),
                'completedAt'     => $enrollment->getCompletedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Progressions de leçons ─────────────────────────────────────────────
        // On regroupe toutes les progressions de leçons pour cet utilisateur.
        // Note : LessonProgress est lié à CourseEnrollment (pas à User directement).
        // On réutilise $enrollments (déjà chargé ci-dessus) pour éviter une 2ème requête SQL.
        $lessonProgressData = [];
        foreach ($enrollments as $enrollment) {
            // findByEnrollmentWithLesson() fait un FETCH JOIN sur la leçon → pas de N+1
            foreach ($this->lessonProgressRepository->findByEnrollmentWithLesson($enrollment) as $progress) {
                $lessonProgressData[] = [
                    'courseId'            => $enrollment->getCourse()->getId(),
                    'lessonId'            => $progress->getLesson()->getId(),
                    'lessonTitle'         => $progress->getLesson()->getTitle(),
                    'startedAt'           => $progress->getStartedAt()?->format(\DateTimeInterface::ATOM),
                    'completedAt'         => $progress->getCompletedAt()?->format(\DateTimeInterface::ATOM),
                    'lastPositionSeconds' => $progress->getLastPositionSeconds(),
                ];
            }
        }

        // ── Propositions de formation ──────────────────────────────────────────
        // La note de l'équipe est incluse : elle est déjà envoyée par e-mail à la
        // personne avec la réponse. On n'exporte pas qui l'a relue (un membre de
        // l'équipe), seulement quand.
        $courseProposalsData = [];
        foreach ($this->courseProposalRepository->findByUser($user) as $proposal) {
            $courseProposalsData[] = [
                'title'          => $proposal->getTitle(),
                'description'    => $proposal->getDescription(),
                'targetAudience' => $proposal->getTargetAudience(),
                'experience'     => $proposal->getExperience(),
                'level'          => $proposal->getLevel()?->value,
                'portfolioUrl'   => $proposal->getPortfolioUrl(),
                'status'         => $proposal->getStatus()->value,
                'adminNote'      => $proposal->getAdminNote(),
                'reviewedAt'     => $proposal->getReviewedAt()?->format(\DateTimeInterface::ATOM),
                'createdAt'      => $proposal->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Paiements de formations ────────────────────────────────────────────
        $coursePaymentsData = [];
        foreach ($this->coursePaymentRepository->findBy(['user' => $user]) as $payment) {
            $coursePaymentsData[] = [
                'courseId'              => $payment->getCourse()->getId(),
                'courseTitle'           => $payment->getCourse()->getTitle(),
                'amountInCents'         => $payment->getAmountInCents(),
                'status'                => $payment->getStatus(),
                'createdAt'             => $payment->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'refundedAt'            => $payment->getRefundedAt()?->format(\DateTimeInterface::ATOM),
                'stripePaymentIntentId' => $payment->getStripePaymentIntentId(),
            ];
        }

        // ── Abonnements ────────────────────────────────────────────────────────
        // Les références Stripe sont les identifiants sous lesquels Stripe (le
        // prestataire de paiement) connaît la personne : elles font partie de ses
        // données. Ce ne sont pas des secrets : sans la clé d'API de Bazaart,
        // elles ne donnent accès à rien.
        $subscriptionsData = [];
        foreach ($this->subscriptionRepository->findBy(['user' => $user]) as $subscription) {
            $subscriptionsData[] = [
                'plan'                 => $subscription->getPlan(),
                'status'               => $subscription->getStatus(),
                'currentPeriodEnd'     => $subscription->getCurrentPeriodEnd()->format(\DateTimeInterface::ATOM),
                'canceledAt'           => $subscription->getCanceledAt()?->format(\DateTimeInterface::ATOM),
                'createdAt'            => $subscription->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'updatedAt'            => $subscription->getUpdatedAt()->format(\DateTimeInterface::ATOM),
                'stripeSubscriptionId' => $subscription->getStripeSubscriptionId(),
                'stripeCustomerId'     => $subscription->getStripeCustomerId(),
            ];
        }

        // ── Profil de versement créateur ───────────────────────────────────────
        // RGPD art. 15 (droit d'accès) + art. 20 (portabilité) :
        //   L'utilisateur a le droit de savoir quelles données bancaires sont en BDD.
        //   On exporte les métadonnées du profil (statut, dates) mais PAS l'IBAN complet
        //   ni le document d'identité en clair — l'export JSON n'est pas un canal sécurisé.
        //   On signale l'existence du document pour que l'utilisateur sache qu'un fichier
        //   est stocké. L'IBAN est partiellement masqué (4 derniers chiffres visibles,
        //   comme les relevés bancaires) pour confirmer quel compte est enregistré
        //   sans exposer la totalité du numéro dans un fichier JSON téléchargeable.
        $payoutProfileExport = null;
        $payoutProfile = $this->creatorPayoutProfileRepository->findByUser($user);
        if ($payoutProfile !== null) {
            // Masquage partiel de l'IBAN : on ne garde que les 4 derniers caractères.
            // Ex : "FR7630006000011234567890189" → "****890189" (non, trop long)
            //      On affiche IBAN pays + 4 derniers chiffres, reste masqué.
            $ibanRaw    = $payoutProfile->getIban();
            $ibanMasked = strlen($ibanRaw) > 4
                ? substr($ibanRaw, 0, 2) . str_repeat('*', strlen($ibanRaw) - 6) . substr($ibanRaw, -4)
                : $ibanRaw; // si IBAN très court (ne devrait pas arriver)

            $payoutProfileExport = [
                'iban_masque'            => $ibanMasked,
                'bic'                    => $payoutProfile->getBic(),
                // SIRET : donnée fiscale, on peut l'exposer (registre public)
                'siret'                  => $payoutProfile->getSiret(),
                'titulaire_compte'       => $payoutProfile->getAccountHolderName(),
                'document_identite'      => $payoutProfile->hasIdentityDocument()
                    ? 'Fichier fourni (non exporté pour raisons de sécurité)'
                    : null,
                'nom_original_document'  => $payoutProfile->getIdentityDocumentOriginalName(),
                'statut_verification'    => $payoutProfile->getStatus()->value,
                // Jour du dernier versement noté par l'équipe : le dossier est
                // effacé 6 mois après, sans nouveau versement (ADR-0044).
                'dernier_versement_le'   => $payoutProfile->getLastPayoutAt()?->format('Y-m-d'),
                'soumis_le'              => $payoutProfile->getSubmittedAt()->format(\DateTimeInterface::ATOM),
                'mis_a_jour_le'          => $payoutProfile->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Mon atelier : candidatures (ADR-0040) ─────────────────────────────
        // Les notes sont du texte écrit par l'artiste : elles font partie de ses
        // données et sont exportées en entier (droit à la portabilité, art. 20).
        $applicationsData = [];
        foreach ($this->applicationRepository->findAllForUser($user) as $application) {
            $applicationsData[] = [
                'id'                    => $application->getId(),
                'origine'               => $application->isExternal() ? 'extérieure' : 'catalogue Bazaart',
                'opportunite_id'        => $application->getResource()?->getId(),
                'titre'                 => $application->getDisplayTitle(),
                'organisme'             => $application->getDisplayOrganization(),
                'lien'                  => $application->getExternalUrl(),
                'etape'                 => $application->getStage()->label(),
                'date_limite_perso'     => $application->getPersonalDeadline()?->format('Y-m-d'),
                'notes'                 => $application->getNotes(),
                'deposee_le'            => $application->getSubmittedAt()?->format(\DateTimeInterface::ATOM),
                'close_le'              => $application->getClosedAt()?->format(\DateTimeInterface::ATOM),
                'ajoutee_le'            => $application->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'modifiee_le'           => $application->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        // ── Assemblage final ───────────────────────────────────────────────────
        // Structure JSON conforme aux recommandations CNIL pour l'export de données.
        return [
            'export_date'         => (new \DateTime())->format(\DateTimeInterface::ATOM),
            'platform'            => 'Bazaart — bazaart.fr',
            // Volontairement absents : le mot de passe et le jeton de réinitialisation.
            // Même hachés, ce sont des clés d'accès au compte : les mettre dans un
            // fichier téléchargeable affaiblirait sa sécurité.
            'user'                => [
                'id'          => $user->getId(),
                'email'       => $user->getEmail(),
                // Prénom et nom saisis à l'inscription (absents de l'export jusqu'ici).
                'firstName'   => $user->getFirstName(),
                'lastName'    => $user->getLastName(),
                'roles'       => $user->getRoles(),
                'isVerified'  => $user->isVerified(),
                'createdAt'   => $user->getCreatedAt()?->format(\DateTimeInterface::ATOM),
                // Réponses à l'onboarding et fin de la période d'essai.
                'onboardingCompleted' => $user->isOnboardingCompleted(),
                'lookingFor'          => $user->getLookingFor(),
                'lookingForOther'     => $user->getLookingForOther(),
                'trialEndsAt'         => $user->getTrialEndsAt()?->format(\DateTimeInterface::ATOM),
                // Dernière connexion et, si le compte est inactif depuis 3 ans,
                // date de l'e-mail qui annonce sa suppression (ADR-0042).
                'lastLoginAt'             => $user->getLastLoginAt()?->format(\DateTimeInterface::ATOM),
                'inactivityWarningSentAt' => $user->getInactivityWarningSentAt()?->format(\DateTimeInterface::ATOM),
                // Choix « Structure » fait à l'inscription (ADR-0046), null sinon
                // ou une fois la structure validée.
                'structureRequestedAt'    => $user->getStructureRequestedAt()?->format(\DateTimeInterface::ATOM),
            ],
            'artist_profile'       => $artistProfileData,
            // Profil de structure et état de la demande (ADR-0046), null sans profil
            'organization_profile' => $organizationData,
            'resources_submitted'  => $resourcesData,
            'resource_favorites'   => $favoritesData,
            'resource_alert'       => $alertData,
            'matching_views'       => $matchingViewsData,
            'posts'                => $postsData,
            'comments'             => $commentsData,
            'post_likes'           => $postLikesData,
            'messages_sent'        => $messagesData,
            'forum_threads'        => $threadsData,
            'forum_replies'        => $repliesData,
            'forum_reactions'      => $forumReactionsData,
            'notifications'        => $notifData,
            'live_registrations'   => $livesData,
            // Données de formation — ajoutées conformément au droit à la portabilité
            'course_enrollments'   => $enrollmentsData,
            'lesson_progress'      => $lessonProgressData,
            'course_proposals'     => $courseProposalsData,
            'course_payments'      => $coursePaymentsData,
            'subscriptions'        => $subscriptionsData,
            // Données de versement créateur — IBAN masqué, SIRET et statut exportés
            'creator_payout'       => $payoutProfileExport,
            // Mon atelier : candidatures suivies (catalogue et extérieures), avec les notes
            'atelier_candidatures' => $applicationsData,
        ];
    }

    /**
     * Anonymise un compte utilisateur (droit à l'effacement — RGPD art. 17).
     *
     * Opérations effectuées :
     *   0. Arrête chez Stripe les abonnements en cours (AccountErasureService).
     *      Si Stripe ne répond pas, une SubscriptionCancellationException est levée
     *      AVANT toute autre opération : rien n'est modifié, le membre peut réessayer.
     *   1. Supprime le profil de versement créateur (IBAN, BIC, SIRET) + fichier d'identité
     *      → données bancaires et biométriques : pas de raison de les conserver (minimisation)
     *   2. Remplace l'email par un pseudonyme non identifiant
     *   3. Invalide le mot de passe (hash d'une chaîne aléatoire → compte inutilisable)
     *   4. Réinitialise les rôles à ROLE_USER (retire les privilèges éventuels)
     *   5. Marque le compte comme non vérifié
     *   6. Enregistre la date d'anonymisation (traçabilité RGPD) ; un compte déjà
     *      anonymisé garde sa date d'origine
     *   7. Efface les données personnelles : prénom, nom, profils artiste et
     *      structure, photos, notifications, favoris… (AccountErasureService,
     *      décision de Gaëlle du 21/12/2026, ADR-0041), ainsi que les candidatures
     *      de « Mon atelier », notes comprises (ADR-0040), le choix « Structure »
     *      fait à l'inscription et les dates d'une demande de compte structure pas
     *      encore validée (ADR-0046)
     *   8. Persiste le tout en une seule transaction, puis supprime les fichiers
     *      (photo, logo) une fois la transaction validée
     *
     * Peut être rappelée sur un compte déjà supprimé : c'est ce que fait la
     * commande app:rgpd:effacer-comptes-supprimes pour les comptes supprimés
     * avant l'effacement (ADR-0041).
     *
     * Ce que cette méthode NE fait PAS :
     *   - Ne supprime pas les posts, ressources, messages (intégrité référentielle) :
     *     ils restent affichés sous « Compte supprimé » (User::getPublicName())
     *   - Ne supprime pas l'historique des paiements et abonnements (obligation
     *     comptable) : un abonnement arrêté reste en base, au statut « canceled »
     *   - Ne supprime pas l'entité OrganizationProfile : elle est effacée en place, car
     *     sa suppression supprimerait aussi la ligne users (cascade Doctrine)
     *
     * Sécurité du hash de remplacement :
     *   bin2hex(random_bytes(32)) génère 64 caractères hexadécimaux aléatoires
     *   (256 bits d'entropie). Hashé avec bcrypt, ce mot de passe est
     *   cryptographiquement inutilisable — personne ne peut retrouver la valeur
     *   d'origine ni se connecter avec.
     *
     * @param User $user L'utilisateur à anonymiser
     *
     * @throws SubscriptionCancellationException si un abonnement n'a pas pu être arrêté
     */
    public function anonymizeUser(User $user): void
    {
        // Guard null : getId() retourne ?int car Doctrine initialise l'id à null
        // avant que l'entité soit persistée (INSERT). Si l'entité n'est pas encore
        // en base, sprintf() génèrerait "anonymise_@bazaart-deleted.fr" (id vide),
        // ce qui violerait la contrainte UNIQUE de la colonne email.
        // On lève une LogicException car c'est une erreur de programmation,
        // pas une erreur utilisateur — un utilisateur anonymisable doit avoir un id.
        $userId = $user->getId() ?? throw new \LogicException(
            'Impossible d\'anonymiser un utilisateur sans identifiant persisté en base.'
        );

        // ── Arrêt des abonnements ─────────────────────────────────────────────
        // En premier : si Stripe échoue, l'exception part avant toute
        // modification (pièce d'identité comprise). Une fois le compte supprimé,
        // la personne ne pourrait plus se connecter pour arrêter elle-même ses
        // prélèvements.
        $this->accountErasureService->stopSubscriptions($user);

        // ── Suppression du profil de versement créateur ───────────────────────
        // RGPD art. 5 — principe de minimisation des données :
        //   Un IBAN, un BIC, un SIRET et une pièce d'identité sont des données à
        //   caractère personnel hautement sensibles. Il n'existe aucune base légale
        //   justifiant leur conservation après que l'utilisateur a demandé l'effacement
        //   de son compte. On les SUPPRIME, on ne les anonymise pas.
        //
        // Pourquoi ne pas se fier à la cascade ON DELETE de la FK ?
        //   La cascade `onDelete: 'CASCADE'` de creator_payout_profiles.user_id
        //   ne se déclenche que lors d'un DELETE SQL sur la ligne `users`.
        //   Or anonymizeUser() ne supprime PAS la ligne — elle l'UPDATE.
        //   La cascade est donc inopérante ici : on doit agir explicitement.
        $payoutProfile = $this->creatorPayoutProfileRepository->findByUser($user);

        if ($payoutProfile !== null) {
            // a) Supprimer le fichier de pièce d'identité sur le disque.
            //    On vérifie que le chemin est défini avant d'appeler delete() — même si
            //    delete() est idempotente (ne lève pas si le fichier est absent), c'est
            //    plus explicite et évite un appel inutile avec un chemin null.
            $documentPath = $payoutProfile->getIdentityDocumentPath();
            if ($documentPath !== null) {
                // delete() supprime le fichier physique dans var/secure_uploads/.
                // Si le fichier a déjà été supprimé manuellement, l'appel est silencieux.
                $this->creatorDocumentStorage->delete($documentPath);
            }

            // b) Supprimer l'entité CreatorPayoutProfile de la base de données.
            //    remove() marque l'entité pour suppression ; le DELETE SQL sera émis
            //    lors du flush() ci-dessous (dans la même transaction que les UPDATE User).
            //    On supprime l'entité complète — IBAN, BIC, SIRET, nom du titulaire —
            //    car aucune de ces données n'a de valeur archivistique après l'effacement.
            $this->entityManager->remove($payoutProfile);
        }

        // ── Remplacement de l'email ────────────────────────────────────────────
        // Format : "anonymise_{id}@bazaart-deleted.fr"
        // - Unique grâce à l'id (évite les conflits d'unicité en BDD)
        // - Clairement identifiable comme anonymisé (facilite la maintenance)
        // - Domaine factice (@bazaart-deleted.fr) qui n'existe pas → pas d'email
        //   accidentellement envoyé vers une adresse réelle ; de plus, aucun e-mail
        //   ne part vers ce domaine (DeletedAccountMailGuard)
        $user->setEmail(sprintf('anonymise_%d@%s', $userId, User::DELETED_ACCOUNT_EMAIL_DOMAIN));

        // ── Invalidation du mot de passe ───────────────────────────────────────
        // On hache une chaîne aléatoire de 32 octets (256 bits d'entropie).
        // Le résultat est un hash bcrypt valide mais dont l'entrée est inconnue :
        // personne (y compris l'équipe Bazaart) ne peut retrouver la valeur originale.
        $randomPassword = bin2hex(random_bytes(32));
        $hashedPassword = $this->passwordHasher->hashPassword($user, $randomPassword);
        $user->setPassword($hashedPassword);

        // ── Réinitialisation des rôles ─────────────────────────────────────────
        // On retire ROLE_ARTIST, ROLE_STRUCTURE, etc. pour éviter qu'un compte
        // anonymisé ait des privilèges résiduels si la session n'était pas fermée.
        $user->setRoles(['ROLE_USER']);

        // ── Désactivation de la vérification ──────────────────────────────────
        // isVerified = false bloque une éventuelle reconnexion via "compte vérifié".
        $user->setIsVerified(false);

        // ── Horodatage de l'anonymisation ──────────────────────────────────────
        // Conserve la date pour les audits RGPD (registre des traitements).
        // C'est la seule donnée "personnelle" restante — mais une date n'identifie pas.
        // Un compte déjà supprimé (commande app:rgpd:effacer-comptes-supprimes) garde
        // la date de sa demande d'origine.
        if ($user->getAnonymizedAt() === null) {
            $user->setAnonymizedAt(new \DateTime());
        }

        // ── Effacement des données personnelles et persistance ─────────────────
        // Tout part dans une seule transaction :
        //   - DELETE sur creator_payout_profiles (si profil présent, voir remove() ci-dessus)
        //   - DELETE des notifications, favoris, alerte, candidatures de l'atelier…
        //     (AccountErasureService)
        //   - UPDATE sur users (dont structure_requested_at), artist_profiles,
        //     organization_profiles (profil de structure effacé en place)
        // L'atomicité garantit qu'on n'a pas de compte "à moitié anonymisé" si une
        // erreur survient en cours de traitement.
        $filesToDelete = [];
        $this->entityManager->wrapInTransaction(function () use ($user, &$filesToDelete): void {
            $filesToDelete = $this->accountErasureService->erasePersonalData($user);
            $this->entityManager->flush();
        });

        // Photo et logo : supprimés seulement une fois la transaction validée.
        $this->accountErasureService->deleteFiles($filesToDelete);
    }
}
