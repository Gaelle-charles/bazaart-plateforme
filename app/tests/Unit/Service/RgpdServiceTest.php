<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\ArtistProfile;
use App\Entity\Comment;
use App\Entity\CreatorPayoutProfile;
use App\Entity\OrganizationProfile;
use App\Entity\Post;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\StructureType;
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
use App\Service\AccountErasureService;
use App\Service\CreatorDocumentStorage;
use App\Service\RgpdService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * RgpdServiceTest — Tests unitaires du service RGPD (effacement, art. 17 ;
 * accès et portabilité, art. 15 et 20).
 *
 * On cible principalement anonymizeUser() et la bonne prise en charge du
 * CreatorPayoutProfile (données bancaires + pièce d'identité) introduit par ADR-0027,
 * puis le contenu de l'export JSON (exportUserData()).
 *
 * STRATÉGIE :
 *   - Tests UNITAIRES : pas de BDD, pas de kernel Symfony, tout est mocké.
 *   - On vérifie que la logique de suppression (fichier + entité) est appelée
 *     dans les bons scénarios.
 *   - On ne teste PAS le hash bcrypt (logique interne du PasswordHasher mocké),
 *     ni les assertions sur User::setEmail() — ces comportements sont des
 *     responsabilités d'autres composants.
 *
 * SCÉNARIOS COUVERTS :
 *   1. anonymizeUser() sans profil de versement → flush() appelé, delete() NOT appelé
 *   2. anonymizeUser() avec profil + document → delete() appelé, remove() appelé
 *   3. anonymizeUser() avec profil SANS document → delete() NOT appelé, remove() appelé
 *   4. anonymizeUser() sans id → LogicException levée avant toute opération
 *   5. anonymizeUser() → efface les données personnelles DANS la transaction, puis
 *      supprime les fichiers (photo, logo) APRÈS ; le profil artiste n'est plus
 *      visible des autres membres (isPubliclyVisible() = false)
 *   5 bis. anonymizeUser() dont la transaction échoue → aucun fichier supprimé
 *   5 ter. anonymizeUser() arrête les abonnements EN PREMIER ; si Stripe échoue,
 *      rien n'est modifié (e-mail, pièce d'identité, données personnelles)
 *   6. exportUserData() → prénom, nom et profil organisation présents
 *   7. exportUserData() → commentaires et abonnements repris de la base
 *   8. exportUserData() sans activité → toutes les rubriques présentes, vides
 *   9. anonymizeUser() avec profil d'organisation (ADR-0044) → le profil reste relié
 *      au compte (jamais remove()) ; son effacement est confié à AccountErasureService,
 *      le logo est supprimé du disque après la transaction
 *  10. exportUserData() → bloc organization_profile complet (type, dates de la
 *      demande) et structureRequestedAt (ADR-0044) ; null sans profil
 *
 * L'effacement lui-même (candidatures de « Mon atelier », choix « Structure » fait à
 * l'inscription, profil de structure effacé en place) est fait par
 * AccountErasureService, simulé ici : il est vérifié sur une vraie base dans
 * tests/E2E/AccountDeletionTest.php et tests/E2E/StructureExperienceTest.php, et
 * OrganizationProfileService::anonymizeProfile() dans OrganizationProfileServiceTest.
 *
 * Les tests 9 et 10 portent l'attribut #[AllowMockObjectsWithoutExpectations] : les
 * doubles du setUp() qui ne les concernent pas (dépôts de l'export, hacheur…) restent
 * sans attente, et PHPUnit 12 le signalerait sinon. Les doubles qu'ils vérifient
 * (EntityManager, AccountErasureService) ont des attentes explicites.
 */
#[CoversClass(RgpdService::class)]
class RgpdServiceTest extends TestCase
{
    // ─── Mocks des dépendances ────────────────────────────────────────────────

    /** @var EntityManagerInterface&MockObject */
    private EntityManagerInterface $entityManager;

    /** @var UserPasswordHasherInterface&MockObject */
    private UserPasswordHasherInterface $passwordHasher;

    /** @var ResourceRepository&MockObject */
    private ResourceRepository $resourceRepository;

    /** @var PostRepository&MockObject */
    private PostRepository $postRepository;

    /** @var MessageRepository&MockObject */
    private MessageRepository $messageRepository;

    /** @var ForumThreadRepository&MockObject */
    private ForumThreadRepository $forumThreadRepository;

    /** @var ForumReplyRepository&MockObject */
    private ForumReplyRepository $forumReplyRepository;

    /** @var NotificationRepository&MockObject */
    private NotificationRepository $notificationRepository;

    /** @var LiveAttendeeRepository&MockObject */
    private LiveAttendeeRepository $liveAttendeeRepository;

    /** @var CourseEnrollmentRepository&MockObject */
    private CourseEnrollmentRepository $courseEnrollmentRepository;

    /** @var LessonProgressRepository&MockObject */
    private LessonProgressRepository $lessonProgressRepository;

    /** @var CreatorPayoutProfileRepository&MockObject */
    private CreatorPayoutProfileRepository $creatorPayoutProfileRepository;

    /** @var CreatorDocumentStorage&MockObject */
    private CreatorDocumentStorage $creatorDocumentStorage;

    // Dépôts ajoutés pour un export complet (art. 15).

    /** @var CommentRepository&MockObject */
    private CommentRepository $commentRepository;

    /** @var PostLikeRepository&MockObject */
    private PostLikeRepository $postLikeRepository;

    /** @var ForumReactionRepository&MockObject */
    private ForumReactionRepository $forumReactionRepository;

    /** @var ResourceFavoriteRepository&MockObject */
    private ResourceFavoriteRepository $resourceFavoriteRepository;

    /** @var ResourceAlertRepository&MockObject */
    private ResourceAlertRepository $resourceAlertRepository;

    /** @var MatchConsultationRepository&MockObject */
    private MatchConsultationRepository $matchConsultationRepository;

    /** @var SubscriptionRepository&MockObject */
    private SubscriptionRepository $subscriptionRepository;

    /** @var CoursePaymentRepository&MockObject */
    private CoursePaymentRepository $coursePaymentRepository;

    /** @var CourseProposalRepository&MockObject */
    private CourseProposalRepository $courseProposalRepository;

    /** @var AccountErasureService&MockObject */
    private AccountErasureService $accountErasureService;

    /** @var OpportunityApplicationRepository&MockObject */
    private OpportunityApplicationRepository $applicationRepository;

    /** Service testé (recréé avant chaque test) */
    private RgpdService $service;

    // ─── setUp ───────────────────────────────────────────────────────────────

    protected function setUp(): void
    {
        // On crée des mocks PHPUnit pour toutes les dépendances du service.
        // createMock() génère un objet qui répond null à toutes les méthodes par défaut,
        // et qu'on programme avec ->method()->willReturn() / ->expects() au cas par cas.
        $this->entityManager              = $this->createMock(EntityManagerInterface::class);
        $this->passwordHasher             = $this->createMock(UserPasswordHasherInterface::class);
        $this->resourceRepository         = $this->createMock(ResourceRepository::class);
        $this->postRepository             = $this->createMock(PostRepository::class);
        $this->messageRepository          = $this->createMock(MessageRepository::class);
        $this->forumThreadRepository      = $this->createMock(ForumThreadRepository::class);
        $this->forumReplyRepository       = $this->createMock(ForumReplyRepository::class);
        $this->notificationRepository     = $this->createMock(NotificationRepository::class);
        $this->liveAttendeeRepository     = $this->createMock(LiveAttendeeRepository::class);
        $this->courseEnrollmentRepository = $this->createMock(CourseEnrollmentRepository::class);
        $this->lessonProgressRepository   = $this->createMock(LessonProgressRepository::class);

        // Les deux nouvelles dépendances RGPD ajoutées pour ADR-0027 :
        $this->creatorPayoutProfileRepository = $this->createMock(CreatorPayoutProfileRepository::class);
        $this->creatorDocumentStorage         = $this->createMock(CreatorDocumentStorage::class);

        // Dépôts de l'export complet. Sans programmation, un mock renvoie un
        // tableau vide (findBy...) ou null (findByUser) : « aucune donnée ».
        $this->commentRepository           = $this->createMock(CommentRepository::class);
        $this->postLikeRepository          = $this->createMock(PostLikeRepository::class);
        $this->forumReactionRepository     = $this->createMock(ForumReactionRepository::class);
        $this->resourceFavoriteRepository  = $this->createMock(ResourceFavoriteRepository::class);
        $this->resourceAlertRepository     = $this->createMock(ResourceAlertRepository::class);
        $this->matchConsultationRepository = $this->createMock(MatchConsultationRepository::class);
        $this->subscriptionRepository      = $this->createMock(SubscriptionRepository::class);
        $this->coursePaymentRepository     = $this->createMock(CoursePaymentRepository::class);
        $this->courseProposalRepository    = $this->createMock(CourseProposalRepository::class);

        // Effacement des données personnelles (ADR-0041) : testé avec une vraie
        // base dans tests/E2E/AccountDeletionTest.php ; ici, on vérifie seulement
        // QUAND anonymizeUser() l'appelle.
        $this->accountErasureService = $this->createMock(AccountErasureService::class);
        $this->accountErasureService->method('erasePersonalData')->willReturn([]);

        // anonymizeUser() enregistre tout dans une transaction : le mock exécute
        // simplement la fonction reçue, comme le ferait Doctrine.
        $this->entityManager
            ->method('wrapInTransaction')
            ->willReturnCallback(fn (callable $func): mixed => $func($this->entityManager));

        // « Mon atelier » (ADR-0040), pour l'export : par défaut, aucune candidature
        // (createMock() renvoie un tableau vide pour un type de retour array).
        $this->applicationRepository = $this->createMock(OpportunityApplicationRepository::class);

        // Le PasswordHasher doit retourner un hash pour que setPassword() puisse être appelé.
        // On retourne une string fictive — on ne teste pas la logique bcrypt ici.
        $this->passwordHasher
            ->method('hashPassword')
            ->willReturn('$2y$10$fakehashfakehashfakehashfakehashfakehashfakehashfakeha');

        // L'EntityManager doit accepter flush() sans erreur dans tous les tests.
        // flush() a un type de retour void : on ne configure pas willReturn() ici
        // (PHPUnit 12 lèverait IncompatibleReturnValueException pour les méthodes void).
        // Les tests qui vérifient que flush() est appelé utilisent expects($this->once()).

        // Instanciation du service avec toutes ses dépendances.
        $this->service = new RgpdService(
            $this->entityManager,
            $this->passwordHasher,
            $this->resourceRepository,
            $this->postRepository,
            $this->messageRepository,
            $this->forumThreadRepository,
            $this->forumReplyRepository,
            $this->notificationRepository,
            $this->liveAttendeeRepository,
            $this->courseEnrollmentRepository,
            $this->lessonProgressRepository,
            $this->creatorPayoutProfileRepository,
            $this->creatorDocumentStorage,
            $this->commentRepository,
            $this->postLikeRepository,
            $this->forumReactionRepository,
            $this->resourceFavoriteRepository,
            $this->resourceAlertRepository,
            $this->matchConsultationRepository,
            $this->subscriptionRepository,
            $this->coursePaymentRepository,
            $this->courseProposalRepository,
            $this->accountErasureService,
            $this->applicationRepository,
        );
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // TESTS : anonymizeUser() — gestion du CreatorPayoutProfile
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Cas 1 : l'utilisateur n'a PAS de profil de versement.
     *
     * Comportement attendu :
     *   - findByUser() retourne null → pas de suppression
     *   - CreatorDocumentStorage::delete() NE doit PAS être appelé
     *   - EntityManager::remove() NE doit PAS être appelé
     *   - flush() est bien appelé (l'anonymisation User se fait quand même)
     */
    public function testAnonymizeUser_SansProfilVersement_NeSupprimePasDocument(): void
    {
        // Aucun profil de versement pour cet utilisateur
        $this->creatorPayoutProfileRepository
            ->method('findByUser')
            ->willReturn(null);

        // On VÉRIFIE que delete() n'est PAS appelé (pas de fichier à supprimer)
        $this->creatorDocumentStorage
            ->expects($this->never())
            ->method('delete');

        // On VÉRIFIE que remove() n'est PAS appelé (rien à supprimer en BDD)
        $this->entityManager
            ->expects($this->never())
            ->method('remove');

        // On VÉRIFIE que flush() est bien appelé malgré l'absence de profil
        $this->entityManager
            ->expects($this->once())
            ->method('flush');

        $user = $this->makeUser();
        $this->service->anonymizeUser($user);
        // Si on arrive ici sans exception, le test est réussi.
        $this->addToAssertionCount(1); // compteur pour phpunit (pas d'assertion explicite)
    }

    /**
     * Cas 2 : l'utilisateur a un profil de versement ET une pièce d'identité.
     *
     * Comportement attendu :
     *   - findByUser() retourne un CreatorPayoutProfile avec document
     *   - CreatorDocumentStorage::delete('creator-docs/xxx.pdf') est appelé UNE FOIS
     *   - EntityManager::remove($profile) est appelé UNE FOIS
     *   - flush() est appelé UNE FOIS (englobe le DELETE + les UPDATE User)
     *
     * C'est le scénario RGPD critique : s'assurer qu'aucune donnée bancaire
     * ni pièce d'identité ne subsiste après la demande d'effacement.
     */
    public function testAnonymizeUser_AvecProfilEtDocument_SupprimeFichierEtEntite(): void
    {
        $documentPath = 'creator-docs/user42_abc123.pdf';

        // Crée un mock de CreatorPayoutProfile avec un document renseigné
        $profile = $this->createMock(CreatorPayoutProfile::class);
        $profile->method('getIdentityDocumentPath')->willReturn($documentPath);

        // Le repository retourne ce profil pour notre utilisateur
        $this->creatorPayoutProfileRepository
            ->method('findByUser')
            ->willReturn($profile);

        // ASSERTION PRINCIPALE : delete() doit être appelé UNE FOIS avec le bon chemin
        // C'est ce test qui garantit que la pièce d'identité est bien effacée du disque.
        $this->creatorDocumentStorage
            ->expects($this->once())
            ->method('delete')
            ->with($documentPath); // on vérifie que le bon chemin est passé

        // ASSERTION PRINCIPALE : remove() doit être appelé UNE FOIS avec le bon profil
        // C'est ce test qui garantit que l'IBAN/BIC/SIRET sont bien supprimés de la BDD.
        $this->entityManager
            ->expects($this->once())
            ->method('remove')
            ->with($profile); // on vérifie que c'est bien ce profil qui est supprimé

        // flush() doit être appelé UNE FOIS (transaction atomique)
        $this->entityManager
            ->expects($this->once())
            ->method('flush');

        $user = $this->makeUser();
        $this->service->anonymizeUser($user);
    }

    /**
     * Cas 3 : l'utilisateur a un profil de versement SANS pièce d'identité.
     *
     * Certains utilisateurs peuvent avoir renseigné leurs coordonnées bancaires
     * sans avoir encore uploadé leur pièce d'identité (brouillon).
     *
     * Comportement attendu :
     *   - getIdentityDocumentPath() retourne null → delete() NE doit PAS être appelé
     *   - remove() doit quand même être appelé (les données bancaires restantes sont supprimées)
     *   - flush() est appelé
     */
    public function testAnonymizeUser_AvecProfilSansDocument_NeSupprimeQueLEntite(): void
    {
        // Profil sans document (champ identityDocumentPath = null)
        $profile = $this->createMock(CreatorPayoutProfile::class);
        $profile->method('getIdentityDocumentPath')->willReturn(null);

        $this->creatorPayoutProfileRepository
            ->method('findByUser')
            ->willReturn($profile);

        // Pas de fichier → delete() NE doit PAS être appelé
        $this->creatorDocumentStorage
            ->expects($this->never())
            ->method('delete');

        // Mais l'entité doit quand même être supprimée (IBAN, SIRET en BDD)
        $this->entityManager
            ->expects($this->once())
            ->method('remove')
            ->with($profile);

        $this->entityManager
            ->expects($this->once())
            ->method('flush');

        $user = $this->makeUser();
        $this->service->anonymizeUser($user);
    }

    /**
     * Cas 4 : utilisateur sans identifiant BDD (jamais persisté).
     *
     * anonymizeUser() doit lever une LogicException si l'utilisateur n'a pas d'id.
     * Cela protège contre l'anonymisation d'un objet User non persisté, ce qui
     * produirait un email non-unique ("anonymise_@bazaart-deleted.fr").
     *
     * En pratique ce cas ne devrait jamais arriver (l'utilisateur est chargé depuis
     * la BDD avant d'appeler cette méthode), mais le guard est là pour la robustesse.
     */
    public function testAnonymizeUser_SansId_LeveLogicException(): void
    {
        // Un User sans id (getId() retourne null) — simule un objet non persisté
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(null);

        // Ni delete(), ni remove(), ni flush() ne doivent être appelés
        // (l'exception est levée avant)
        $this->creatorDocumentStorage->expects($this->never())->method('delete');
        $this->entityManager->expects($this->never())->method('remove');
        $this->entityManager->expects($this->never())->method('flush');

        // On attend une LogicException
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/sans identifiant/i');

        $this->service->anonymizeUser($user);
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // TESTS : profil d'organisation et demande de compte structure (ADR-0044)
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Cas 9 : le profil d'organisation n'est jamais supprimé, car la cascade remove de
     * OrganizationProfile::$user supprimerait aussi la ligne users. Il est effacé EN
     * PLACE par AccountErasureService::erasePersonalData() (simulé ici, vérifié sur
     * une vraie base par les tests E2E), qui renvoie le chemin du logo : le fichier
     * n'est supprimé qu'une fois la transaction faite.
     *
     * Ordre vérifié dans un journal partagé par les willReturnCallback() :
     * effacement, puis flush(), puis suppression du logo.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testAnonymizeUser_AvecProfilOrganisation_EffaceEnPlaceSansSupprimer(): void
    {
        $user = $this->makeStructureUser();
        $user->setStructureRequestedAt(new \DateTimeImmutable('-3 days'));
        $orgProfile = $this->makeOrganizationProfile($user);
        $logoPath   = 'uploads/logos/logo_abc123.png';

        /** @var list<string> $calls */
        $calls = [];
        $erasure = $this->createMock(AccountErasureService::class);
        $erasure->expects($this->once())
            ->method('erasePersonalData')
            ->with($this->identicalTo($user))
            ->willReturnCallback(static function () use (&$calls, $logoPath): array {
                $calls[] = 'effacement';
                return [$logoPath];
            });
        $erasure->expects($this->once())
            ->method('deleteFiles')
            ->with([$logoPath])
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'logo';
            });
        $this->entityManager
            ->expects($this->once())
            ->method('flush')
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'flush';
            });
        // remove() n'est appelé avec AUCUN OrganizationProfile (ici, rien à supprimer
        // du tout : pas de profil de versement).
        $this->entityManager
            ->expects($this->any())
            ->method('remove')
            ->willReturnCallback(static function (object $entity) use (&$calls): void {
                $calls[] = 'remove ' . $entity::class;
            });

        $this->serviceAvec($erasure)->anonymizeUser($user);

        $this->assertSame(['effacement', 'flush', 'logo'], $calls);
        // Le profil reste relié au compte (pas d'orphanRemoval déclenché).
        $this->assertSame($orgProfile, $user->getOrganizationProfile());
        $this->assertNotNull($user->getAnonymizedAt());
    }

    /**
     * Cas 10 : export (droit d'accès, art. 15). Le bloc organization_profile reprend
     * le profil, son type (par son libellé) et l'état de la demande (dates d'envoi, de
     * refus et de validation) ; le bloc user, le choix « Structure » de l'inscription.
     * L'admin qui a validé n'est pas exporté (donnée de l'équipe).
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testExportUserData_AvecProfilOrganisation_ExporteLeProfilEtLaDemande(): void
    {
        $user = $this->makeStructureUser();
        $requestedAt = new \DateTimeImmutable('2026-12-01T10:00:00+00:00');
        $user->setStructureRequestedAt($requestedAt);

        $appliedAt  = new \DateTime('2026-12-02T09:30:00+00:00');
        $rejectedAt = new \DateTimeImmutable('2026-12-05T16:45:00+00:00');
        $orgProfile = $this->makeOrganizationProfile($user)
            ->setSiret('12345678901234')
            ->setDescription('Théâtre et conte.')
            ->setWebsiteUrl('https://www.lambi.fr')
            ->setLocation('Pointe-à-Pitre')
            ->setLogoPath('uploads/logos/logo_abc123.png')
            ->setStructureApplicationAt($appliedAt)
            ->setStructureRejectedAt($rejectedAt)
            ->setStructureActivationValidatedBy((new User())->setEmail('admin@bazaart.fr'));
        // Dates de création et de modification posées comme au premier
        // enregistrement (PrePersist).
        $orgProfile->initTimestamps();
        // L'export ne touche à rien : ni flush, ni remove.
        $this->entityManager->expects($this->never())->method($this->anything());

        $data = $this->service->exportUserData($user);

        $this->assertSame($requestedAt->format(\DateTimeInterface::ATOM), $data['user']['structureRequestedAt']);
        $this->assertSame([
            'name'                   => 'Compagnie du Lambi',
            'structureType'          => 'Collectif ou compagnie',
            'siret'                  => '12345678901234',
            'description'            => 'Théâtre et conte.',
            'websiteUrl'             => 'https://www.lambi.fr',
            'contactEmail'           => 'contact@lambi.fr',
            'location'               => 'Pointe-à-Pitre',
            'logoPath'               => 'uploads/logos/logo_abc123.png',
            'isVerified'             => false,
            'isStructurePartner'     => false,
            'structureApplicationAt' => $appliedAt->format(\DateTimeInterface::ATOM),
            'structureRejectedAt'    => $rejectedAt->format(\DateTimeInterface::ATOM),
            'structureActivatedAt'   => null,
            'createdAt'              => $orgProfile->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updatedAt'              => $orgProfile->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ], $data['organization_profile']);
        // Le bloc suit artist_profile dans l'export.
        $keys = array_keys($data);
        $this->assertSame(array_search('artist_profile', $keys, true) + 1, array_search('organization_profile', $keys, true));
    }

    /** Export sans profil d'organisation ni choix « Structure » : deux valeurs null. */
    #[AllowMockObjectsWithoutExpectations]
    public function testExportUserData_SansProfilOrganisation_BlocNull(): void
    {
        $user = $this->makeStructureUser();
        $this->entityManager->expects($this->never())->method($this->anything());

        $data = $this->service->exportUserData($user);

        $this->assertArrayHasKey('organization_profile', $data);
        $this->assertNull($data['organization_profile']);
        $this->assertNull($data['user']['structureRequestedAt']);
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // TESTS : anonymizeUser() — profil artiste
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Cas 5 : les données personnelles sont effacées DANS la transaction, et les
     * fichiers (photo, logo) supprimés seulement APRÈS.
     *
     * Si la transaction échouait, la base reviendrait en arrière : un profil
     * pointerait alors vers une photo déjà effacée. D'où cet ordre.
     */
    public function testAnonymizeUser_EffaceDansLaTransactionPuisSupprimeLesFichiers(): void
    {
        $user = $this->makeRealUser(42);
        $profile = (new ArtistProfile())
            ->setDisplayName('Kemi Adéola')
            ->setAvatarPath('uploads/avatars/avatar_kemi.jpg');
        $user->setArtistProfile($profile);

        $this->assertTrue($profile->isPubliclyVisible(), 'Avant la suppression, le profil est visible.');

        // Journal des appels, pour vérifier leur ordre.
        $calls = [];
        $erasure = $this->createMock(AccountErasureService::class);
        $erasure->expects($this->once())
            ->method('stopSubscriptions')
            ->with($this->identicalTo($user))
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'abonnements';
            });
        $erasure->expects($this->once())
            ->method('erasePersonalData')
            ->with($this->identicalTo($user))
            ->willReturnCallback(function () use (&$calls): array {
                $calls[] = 'effacement';
                return ['uploads/avatars/avatar_kemi.jpg'];
            });
        $erasure->expects($this->once())
            ->method('deleteFiles')
            ->with(['uploads/avatars/avatar_kemi.jpg'])
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'fichiers';
            });
        $this->entityManager->expects($this->once())
            ->method('flush')
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'enregistrement';
            });

        $this->serviceAvec($erasure)->anonymizeUser($user);

        $this->assertSame(['abonnements', 'effacement', 'enregistrement', 'fichiers'], $calls);
        $this->assertTrue($user->isAnonymized());
        $this->assertFalse($profile->isPubliclyVisible(), 'Après la suppression, le profil ne doit plus être montré.');
    }

    /**
     * Cas 5 bis : la transaction échoue → l'erreur remonte et aucun fichier
     * n'est supprimé (la photo reste, comme le profil qui la référence).
     */
    public function testAnonymizeUser_TransactionEchouee_AucunFichierSupprime(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')
            ->willThrowException(new \RuntimeException('Base indisponible'));

        $erasure = $this->createMock(AccountErasureService::class);
        $erasure->expects($this->never())->method('deleteFiles');

        $this->expectException(\RuntimeException::class);
        $this->serviceAvec($erasure, $entityManager)->anonymizeUser($this->makeRealUser(42));
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // TESTS : exportUserData() — contenu du fichier JSON (art. 15 et 20)
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Cas 6 : le prénom, le nom et le profil organisation figurent dans l'export.
     *
     * Ils en étaient absents. On vérifie aussi ce qui doit rester dehors :
     * le mot de passe (même haché) et l'administrateur qui a validé la structure.
     */
    /**
     * Cas 5 ter : Stripe n'a pas pu arrêter l'abonnement.
     *
     * La suppression doit s'arrêter AVANT toute modification : sinon la personne,
     * déconnectée et sans mot de passe, continuerait d'être prélevée.
     */
    public function testAnonymizeUser_AbonnementNonArrete_RienNestModifie(): void
    {
        $user = $this->makeRealUser(42);
        $user->setFirstName('Kemi');
        $emailAvant = $user->getEmail();

        $payoutProfile = $this->createStub(CreatorPayoutProfile::class);
        $payoutProfile->method('getIdentityDocumentPath')->willReturn('creator-docs/user42.pdf');
        $this->creatorPayoutProfileRepository->method('findByUser')->willReturn($payoutProfile);

        $erasure = $this->createMock(AccountErasureService::class);
        $erasure->method('stopSubscriptions')->willThrowException(new SubscriptionCancellationException());
        $erasure->expects($this->never())->method('erasePersonalData');
        $erasure->expects($this->never())->method('deleteFiles');
        $this->creatorDocumentStorage->expects($this->never())->method('delete');
        $this->entityManager->expects($this->never())->method('remove');
        $this->entityManager->expects($this->never())->method('wrapInTransaction');

        try {
            $this->serviceAvec($erasure)->anonymizeUser($user);
            $this->fail('La suppression aurait dû être interrompue.');
        } catch (SubscriptionCancellationException) {
            // Attendu.
        }

        $this->assertSame($emailAvant, $user->getEmail());
        $this->assertSame('Kemi', $user->getFirstName());
        $this->assertFalse($user->isAnonymized());
    }

    public function testExportUserData_InclutIdentiteEtProfilOrganisation(): void
    {
        $user = $this->makeRealUser(7)
            ->setFirstName('Awa')
            ->setLastName('Diallo');

        // Profil organisation tel qu'il sort de la base : on appelle nous-mêmes
        // initTimestamps(), que Doctrine déclenche normalement à l'INSERT.
        $organization = (new OrganizationProfile())
            ->setUser($user)
            ->setName('Collectif Lakou')
            ->setSiret('12345678900011')
            ->setContactEmail('contact@lakou.exemple.test')
            ->setLocation('Pointe-à-Pitre');
        $organization->initTimestamps();
        $user->setOrganizationProfile($organization);

        $export = $this->service->exportUserData($user);

        $this->assertSame('Awa', $export['user']['firstName']);
        $this->assertSame('Diallo', $export['user']['lastName']);
        $this->assertArrayNotHasKey('password', $export['user']);

        $this->assertSame('Collectif Lakou', $export['organization_profile']['name']);
        $this->assertSame('12345678900011', $export['organization_profile']['siret']);
        $this->assertSame('contact@lakou.exemple.test', $export['organization_profile']['contactEmail']);
        $this->assertSame('Pointe-à-Pitre', $export['organization_profile']['location']);
        $this->assertArrayNotHasKey('structureActivationValidatedBy', $export['organization_profile']);

        // Pas de profil artiste pour ce compte : la rubrique vaut null.
        $this->assertNull($export['artist_profile']);
    }

    /**
     * Cas 7 : les commentaires et les abonnements sont lus en base pour CE compte.
     *
     * Le with() vérifie le critère de recherche : un commentaire se retrouve
     * par son auteur, un abonnement par son titulaire.
     */
    public function testExportUserData_InclutCommentairesEtAbonnements(): void
    {
        $user = $this->makeRealUser(7);

        $comment = (new Comment())
            ->setAuthor($user)
            ->setPost(new Post())
            ->setContent('Bravo pour cette expo !');
        $comment->initCreatedAt();

        $subscription = (new Subscription())
            ->setUser($user)
            ->setStripeSubscriptionId('sub_test_123')
            ->setStripeCustomerId('cus_test_456')
            ->setPlan('monthly')
            ->setStatus('active')
            ->setCurrentPeriodEnd(new \DateTime('2027-01-18 12:00:00'));
        $subscription->initTimestamps();

        $this->commentRepository
            ->expects($this->once())
            ->method('findBy')
            ->with(['author' => $user])
            ->willReturn([$comment]);

        $this->subscriptionRepository
            ->expects($this->once())
            ->method('findBy')
            ->with(['user' => $user])
            ->willReturn([$subscription]);

        $export = $this->service->exportUserData($user);

        $this->assertCount(1, $export['comments']);
        $this->assertSame('Bravo pour cette expo !', $export['comments'][0]['content']);

        $this->assertCount(1, $export['subscriptions']);
        $this->assertSame('monthly', $export['subscriptions'][0]['plan']);
        $this->assertSame('active', $export['subscriptions'][0]['status']);
        $this->assertStringStartsWith('2027-01-18', $export['subscriptions'][0]['currentPeriodEnd']);
        $this->assertNull($export['subscriptions'][0]['canceledAt']);
    }

    /**
     * Cas 8 : un compte sans activité obtient toutes les rubriques, vides.
     *
     * Le format reste le même pour tout le monde : la personne voit qu'une
     * rubrique existe et qu'elle ne contient rien la concernant.
     */
    public function testExportUserData_SansActivite_RubriquesPresentesEtVides(): void
    {
        $export = $this->service->exportUserData($this->makeRealUser(7));

        foreach (['comments', 'post_likes', 'forum_reactions', 'resource_favorites',
                  'matching_views', 'subscriptions', 'course_payments', 'course_proposals'] as $section) {
            $this->assertSame([], $export[$section], sprintf('La rubrique « %s » doit être une liste vide.', $section));
        }

        foreach (['organization_profile', 'resource_alert'] as $section) {
            $this->assertArrayHasKey($section, $export);
            $this->assertNull($export[$section], sprintf('La rubrique « %s » doit valoir null.', $section));
        }
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // HELPERS
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Même service que dans setUp(), avec un autre service d'effacement et,
     * au besoin, un autre EntityManager.
     */
    private function serviceAvec(
        AccountErasureService $erasure,
        ?EntityManagerInterface $entityManager = null,
    ): RgpdService {
        return new RgpdService(
            $entityManager ?? $this->entityManager,
            $this->passwordHasher,
            $this->resourceRepository,
            $this->postRepository,
            $this->messageRepository,
            $this->forumThreadRepository,
            $this->forumReplyRepository,
            $this->notificationRepository,
            $this->liveAttendeeRepository,
            $this->courseEnrollmentRepository,
            $this->lessonProgressRepository,
            $this->creatorPayoutProfileRepository,
            $this->creatorDocumentStorage,
            $this->commentRepository,
            $this->postLikeRepository,
            $this->forumReactionRepository,
            $this->resourceFavoriteRepository,
            $this->resourceAlertRepository,
            $this->matchConsultationRepository,
            $this->subscriptionRepository,
            $this->coursePaymentRepository,
            $this->courseProposalRepository,
            $erasure,
            $this->applicationRepository,
        );
    }

    /**
     * Crée un VRAI User (pas un mock) avec un id, comme s'il sortait de la base.
     *
     * L'id est normalement attribué par PostgreSQL à l'INSERT et n'a pas de
     * setter : on le pose par réflexion (ReflectionProperty::setValue() accepte
     * les propriétés privées depuis PHP 8.1). Les autres champs sont remplis
     * par les setters habituels.
     */
    private function makeRealUser(int $id): User
    {
        $user = (new User())
            ->setEmail('artiste@test.bazaart.fr')
            ->setPassword('hash-initial')
            ->setRoles(['ROLE_ARTIST'])
            ->setIsVerified(true);

        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    /**
     * Crée un mock User minimal avec un id valide.
     *
     * On utilise createMock(User::class) plutôt que new User() car les propriétés
     * typées non initialisées de User (email, password, etc.) provoqueraient des
     * erreurs "typed property not initialized" si on appelait des setters dessus.
     * Avec le mock, toutes les méthodes sont disponibles sans état initial.
     *
     * @return User&MockObject
     */
    private function makeUser(): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);
        $user->method('getEmail')->willReturn('artiste@test.bazaart.fr');
        return $user;
    }

    /**
     * Crée un VRAI compte structure avec un id, pour lire l'état du compte après
     * l'appel (marqueur structureRequestedAt, relation avec le profil d'organisation).
     *
     * L'id est posé par réflexion, comme le ferait Doctrine au chargement : il n'a pas
     * de setter. L'email est renseigné tout de suite, car la propriété typée n'a pas de
     * valeur par défaut (l'export la lit). Voir aussi makeRealUser() (compte artiste).
     */
    private function makeStructureUser(): User
    {
        $user = (new User())
            ->setEmail('structure@test.bazaart.fr')
            ->setRoles(['ROLE_STRUCTURE']);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 42);

        return $user;
    }

    /**
     * Profil d'organisation relié au compte des deux côtés (setUser() d'abord :
     * User::setOrganizationProfile() lit getUser()).
     */
    private function makeOrganizationProfile(User $user): OrganizationProfile
    {
        $orgProfile = (new OrganizationProfile())
            ->setUser($user)
            ->setName('Compagnie du Lambi')
            ->setStructureType(StructureType::CollectiveOrCompany)
            ->setContactEmail('contact@lambi.fr');
        $user->setOrganizationProfile($orgProfile);

        return $orgProfile;
    }
}
