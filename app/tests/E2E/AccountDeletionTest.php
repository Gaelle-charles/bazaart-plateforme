<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\ArtistProfile;
use App\Entity\Conversation;
use App\Entity\CourseProposal;
use App\Entity\ConversationParticipant;
use App\Entity\ForumCategory;
use App\Entity\ForumReply;
use App\Entity\ForumThread;
use App\Entity\Live;
use App\Entity\LiveAttendee;
use App\Entity\MatchConsultation;
use App\Entity\Notification;
use App\Entity\OpportunityApplication;
use App\Entity\OrganizationProfile;
use App\Entity\Post;
use App\Entity\Resource;
use App\Entity\ResourceAlert;
use App\Entity\ResourceFavorite;
use App\Entity\ResourceType;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\LegalStatus;
use App\Enum\LiveStatus;
use App\Enum\NotificationType;
use App\Enum\ResourceStatus;
use App\Tests\Support\FakeStripeHttpClient;

/**
 * AccountDeletionTest — ce que la suppression d'un compte efface, et ce qu'elle garde.
 *
 * Décision de Gaëlle (ADR-0041, 21/12/2026) : faire « ce qui se fait en général
 * pour une suppression de compte ». On efface les données personnelles, on
 * garde les contenus publiés (sous « Compte supprimé ») et l'historique des
 * paiements (obligation comptable).
 *
 * Chaque test passe par le VRAI parcours de suppression (page RGPD, formulaire,
 * jeton CSRF), puis relit la base.
 *
 * SCÉNARIOS :
 *   1. Artiste : prénom, nom et contenu du profil effacés, fichier photo supprimé ;
 *      disciplines et statut juridique gardés
 *   2. Structure : nom, SIRET, description, site, e-mail de contact, ville et
 *      fichier logo effacés
 *   3. Ce qui ne servait qu'à la personne : notifications, favoris, alerte,
 *      historique de matching, proposition de formation, candidatures de
 *      « Mon atelier » (ADR-0040) et inscription à un live à venir supprimés ;
 *      l'inscription à un live passé reste comptée
 *   4. Son nom chez les autres : retiré des notifications de message et de forum
 *      qui viennent d'elle, et d'elles seules
 *   5. Gardé : ses posts et l'historique de son abonnement
 *   6. Abonnement en cours : arrêté chez Stripe, gardé en base au statut « canceled »
 *   7. Stripe en panne : rien n'est modifié, le membre reste connecté et voit
 *      un message lui proposant de réessayer
 *
 * Stripe n'est jamais appelé pour de vrai : FakeStripeHttpClient remplace le
 * réseau et note les requêtes que le SDK aurait envoyées.
 */
final class AccountDeletionTest extends AbstractE2ETestCase
{
    private const AVATAR = 'uploads/avatars/test-suppression-kemi.jpg';
    private const LOGO   = 'uploads/logos/test-suppression-lakou.png';

    private User $artist;
    private User $structure;
    private User $other;
    private User $third;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        // ── L'artiste qui supprimera son compte ─────────────────────────────
        $this->artist = $this->createArtistUser('kemi.adeola@test.fr')
            ->setFirstName('Kemi')
            ->setLastName('Adéola')
            ->setLookingFor(['residence'])
            ->setLookingForOther('Un atelier partagé')
            ->setResetTokenHash('hash-du-jeton');
        $this->artist->setArtistProfile(
            (new ArtistProfile())
                ->setDisplayName('Kemi Adéola')
                ->setBio('Peintre, entre Pointe-à-Pitre et Lagos.')
                ->setLocation('Guadeloupe')
                ->setWebsiteUrl('https://kemi.exemple.test')
                ->setPortfolioUrl('https://kemi.exemple.test/portfolio')
                ->setSocialLinks(['instagram' => 'https://instagram.com/kemi'])
                ->setAvatarPath(self::AVATAR)
                ->setLegalStatus(LegalStatus::ARTISTE_AUTEUR)
        );
        $this->em->persist($this->artist->getArtistProfile());

        // ── La structure qui supprimera son compte ──────────────────────────
        $this->structure = $this->createRegularUser('contact@lakou.test')
            ->setFirstName('Jean')
            ->setLastName('Lakou');
        $this->createOrganizationProfile($this->structure, 'Collectif Lakou')
            ->setSiret('12345678900011')
            ->setWebsiteUrl('https://lakou.exemple.test')
            ->setContactEmail('jean@lakou.test')
            ->setLocation('Basse-Terre')
            ->setLogoPath(self::LOGO);

        // ── Deux autres membres ─────────────────────────────────────────────
        $this->other = $this->createRegularUser('lina.lectrice@test.fr')->setFirstName('Lina');
        $this->third = $this->createRegularUser('awa.diallo@test.fr')->setFirstName('Awa');

        $this->em->flush();

        // Les fichiers existent vraiment sur le disque : on vérifie qu'ils partent.
        foreach ([self::AVATAR, self::LOGO] as $file) {
            $path = $this->publicPath($file);
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, 'image de test');
        }
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        // Si un test échoue avant la suppression, on ne laisse pas traîner les fichiers.
        foreach ([self::AVATAR, self::LOGO] as $file) {
            if (is_file($this->publicPath($file))) {
                unlink($this->publicPath($file));
            }
        }

        parent::tearDown();
    }

    // ─── 1. Artiste ──────────────────────────────────────────────────────────

    public function testArtiste_NomEtProfilEffaces_PhotoSupprimee(): void
    {
        $this->deleteAccountThroughRgpdPage($this->artist);

        $user = $this->reload($this->artist);
        $this->assertNull($user->getFirstName());
        $this->assertNull($user->getLastName());
        $this->assertNull($user->getLookingFor());
        $this->assertNull($user->getLookingForOther());
        $this->assertNull($user->getResetTokenHash());

        $profile = $user->getArtistProfile();
        $this->assertNotNull($profile, 'Le profil reste en base (masqué), vidé de son contenu.');
        $this->assertSame('Compte supprimé', $profile->getDisplayName());
        $this->assertNull($profile->getBio());
        $this->assertNull($profile->getLocation());
        $this->assertNull($profile->getWebsiteUrl());
        $this->assertNull($profile->getPortfolioUrl());
        $this->assertNull($profile->getSocialLinks());
        $this->assertNull($profile->getAvatarPath());
        $this->assertFileDoesNotExist($this->publicPath(self::AVATAR));

        // N'identifie personne, sert aux statistiques : gardé.
        $this->assertSame(LegalStatus::ARTISTE_AUTEUR, $profile->getLegalStatus());
    }

    // ─── 2. Structure ────────────────────────────────────────────────────────

    public function testStructure_CoordonneesEffacees_LogoSupprime(): void
    {
        $this->deleteAccountThroughRgpdPage($this->structure);

        $user = $this->reload($this->structure);
        $this->assertNull($user->getFirstName());
        $this->assertNull($user->getLastName());

        $organization = $user->getOrganizationProfile();
        $this->assertNotNull($organization);
        $this->assertSame('Compte supprimé', $organization->getName());
        $this->assertNull($organization->getSiret());
        $this->assertNull($organization->getDescription());
        $this->assertNull($organization->getWebsiteUrl());
        $this->assertNull($organization->getContactEmail());
        $this->assertNull($organization->getLocation());
        $this->assertNull($organization->getLogoPath());
        $this->assertFileDoesNotExist($this->publicPath(self::LOGO));
    }

    // ─── 3. Ce qui ne servait qu'à la personne ───────────────────────────────

    public function testDonneesPersonnelles_SupprimeesSaufLiveDejaPasse(): void
    {
        $type = (new ResourceType())->setName('Résidence');
        $resource = (new Resource())
            ->setTitle('Résidence de création à Marie-Galante')
            ->setDescription('Trois mois de résidence pour une artiste plasticienne.')
            ->setResourceType($type)
            ->setSubmittedBy($this->other)
            ->setStatus(ResourceStatus::Published);
        $upcoming = $this->createLive('Financer son premier album', '+2 days', LiveStatus::SCHEDULED);
        $past     = $this->createLive('Monter une exposition', '-2 days', LiveStatus::ENDED);

        $this->em->persist($type);
        $this->em->persist($resource);
        $this->em->persist((new ResourceFavorite())->setUser($this->artist)->setResource($resource));
        $this->em->persist((new ResourceAlert())->setUser($this->artist));
        $this->em->persist(new MatchConsultation($this->artist, $resource));
        // « Mon atelier » (ADR-0040) : une opportunité du catalogue et une
        // candidature extérieure, avec des notes personnelles.
        $this->em->persist((new OpportunityApplication($this->artist))->setResource($resource));
        $this->em->persist(
            (new OpportunityApplication($this->artist))
                ->setExternalTitle('Appel à projets de la Région')
                ->setNotes('Relancer la chargée de mission avant le 15.')
        );
        $this->em->persist((new LiveAttendee())->setLive($upcoming)->setUser($this->artist));
        $this->em->persist((new LiveAttendee())->setLive($past)->setUser($this->artist));
        $this->em->persist(
            (new Notification())->setRecipient($this->artist)->setType(NotificationType::NewLive)
        );
        $this->em->persist(
            (new CourseProposal())
                ->setProposedBy($this->artist)
                ->setTitle('Écrire un dossier de résidence')
                ->setDescription('Deux séances pour construire son dossier.')
                ->setTargetAudience('Artistes émergents')
                ->setExperience('Kemi a obtenu trois résidences en Guadeloupe.')
                ->setPortfolioUrl('https://kemi-adeola.example/portfolio')
        );
        $this->em->flush();

        $this->deleteAccountThroughRgpdPage($this->artist);

        $this->em->clear();
        $artist = $this->reload($this->artist);
        foreach ([Notification::class => 'recipient', ResourceFavorite::class => 'user',
                  ResourceAlert::class => 'user', MatchConsultation::class => 'user',
                  CourseProposal::class => 'proposedBy',
                  OpportunityApplication::class => 'user'] as $class => $field) {
            $this->assertSame(0, $this->em->getRepository($class)->count([$field => $artist]), $class);
        }

        $registrations = $this->em->getRepository(LiveAttendee::class)->findBy(['user' => $artist]);
        $this->assertCount(1, $registrations, 'Seule l\'inscription au live passé reste.');
        $this->assertSame('Monter une exposition', $registrations[0]->getLive()->getTitle());
    }

    // ─── 4. Son nom chez les autres ──────────────────────────────────────────

    public function testNotificationsDesAutres_NomRetire_SeulementPourLesSiennes(): void
    {
        // Messages : une conversation avec l'artiste, une autre sans elle.
        $withArtist = $this->createConversation($this->artist, $this->other);
        $withoutArtist = $this->createConversation($this->third, $this->other);

        // Forum : un sujet de Lina où l'artiste a répondu, un autre où non.
        $category = (new ForumCategory())
            ->setName('Général')->setSlug('general')->setDescription('Catégorie de test')
            ->setOrderPosition(0)->setIsActive(true);
        $answered = $this->createThread($category, 'Une imprimerie à conseiller ?', 'une-imprimerie');
        $other    = $this->createThread($category, 'Un local de répétition ?', 'un-local');
        $this->em->persist($category);
        $this->em->persist(
            (new ForumReply())->setThread($answered)->setAuthor($this->artist)->setContent('Essaie celle du Lamentin.')
        );
        $this->em->flush();

        $fromArtist    = $this->notify(NotificationType::NewMessage, 'conversation', $withArtist->getId(), ['senderName' => 'Kemi Adéola']);
        $fromThird     = $this->notify(NotificationType::NewMessage, 'conversation', $withoutArtist->getId(), ['senderName' => 'Awa']);
        $replyArtist   = $this->notify(NotificationType::NewReply, 'forum_thread', $answered->getId(),
            ['threadTitle' => 'Une imprimerie à conseiller ?', 'replyAuthorEmail' => 'kemi.adeola']);
        $replyElsewhere = $this->notify(NotificationType::NewReply, 'forum_thread', $other->getId(),
            ['threadTitle' => 'Un local de répétition ?', 'replyAuthorEmail' => 'awa.diallo']);

        $this->deleteAccountThroughRgpdPage($this->artist);
        $this->em->clear();

        // La notification de l'artiste n'a plus de nom : la page affichera le
        // texte générique. Celle d'Awa ne bouge pas.
        $this->assertNull($this->reloadNotification($fromArtist)->getData());
        $this->assertSame(['senderName' => 'Awa'], $this->reloadNotification($fromThird)->getData());

        // Forum : le titre reste, l'e-mail part, et seulement sur son sujet.
        $this->assertSame(['threadTitle' => 'Une imprimerie à conseiller ?'], $this->reloadNotification($replyArtist)->getData());
        $this->assertSame(
            ['threadTitle' => 'Un local de répétition ?', 'replyAuthorEmail' => 'awa.diallo'],
            $this->reloadNotification($replyElsewhere)->getData()
        );
    }

    // ─── 5. Ce qui est gardé ─────────────────────────────────────────────────

    public function testContenusEtHistoriqueDAbonnement_Gardes(): void
    {
        $this->em->persist((new Post())->setAuthor($this->artist)->setContent('Mon dernier tableau est fini !'));
        $this->createSubscription($this->artist, 'sub_test_ancien', 'canceled');
        $this->em->flush();

        $this->deleteAccountThroughRgpdPage($this->artist);
        $this->em->clear();
        $artist = $this->reload($this->artist);

        $posts = $this->em->getRepository(Post::class)->findBy(['author' => $artist]);
        $this->assertCount(1, $posts);
        $this->assertSame('Mon dernier tableau est fini !', $posts[0]->getContent());

        $subscriptions = $this->em->getRepository(Subscription::class)->findBy(['user' => $artist]);
        $this->assertCount(1, $subscriptions, 'L\'historique des abonnements est gardé (comptabilité).');
        $this->assertSame('sub_test_ancien', $subscriptions[0]->getStripeSubscriptionId());
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /**
     * Supprime le compte comme le ferait la personne : connexion, page RGPD,
     * formulaire « Supprimer mon compte » avec son jeton CSRF.
     */
    /**
     * @param string $expectedRedirect '/' quand la suppression a lieu, la page RGPD
     *                                 quand elle a été interrompue
     */
    private function deleteAccountThroughRgpdPage(User $user, string $expectedRedirect = '/'): void
    {
        $this->loginAs($user);
        $this->client->request('GET', '/profil/rgpd');
        $this->assertResponseIsSuccessful();

        $token = $this->getCsrfTokenFromHtml('#form-delete-account input[name="_token"]');
        $this->client->request('POST', '/profil/rgpd/delete-request', ['_token' => $token]);
        $this->assertResponseRedirects($expectedRedirect);
    }

    private function createSubscription(User $user, string $stripeId, string $status): Subscription
    {
        $subscription = (new Subscription())
            ->setUser($user)
            ->setStripeSubscriptionId($stripeId)
            ->setStripeCustomerId('cus_test_kemi')
            ->setPlan('monthly')
            ->setStatus($status)
            ->setCurrentPeriodEnd(new \DateTime($status === 'canceled' ? '-1 month' : '+20 days'));
        $this->em->persist($subscription);

        return $subscription;
    }

    // ─── 6 et 7. Abonnement ──────────────────────────────────────────────────

    public function testAbonnementEnCours_ArreteChezStripe_GardeEnBase(): void
    {
        $this->createSubscription($this->artist, 'sub_test_ancien', 'canceled');
        $this->createSubscription($this->artist, 'sub_test_actif', 'active');
        $this->em->flush();

        $stripe = FakeStripeHttpClient::install()
            ->willRespond(200, ['id' => 'sub_test_actif', 'object' => 'subscription', 'status' => 'active'])
            ->willRespond(200, ['id' => 'sub_test_actif', 'object' => 'subscription', 'status' => 'canceled']);

        $this->deleteAccountThroughRgpdPage($this->artist);

        // Seul l'abonnement en cours est arrêté ; l'ancien n'est même pas consulté.
        $this->assertSame([
            ['GET', '/v1/subscriptions/sub_test_actif'],
            ['DELETE', '/v1/subscriptions/sub_test_actif'],
        ], $stripe->requests);

        $this->em->clear();
        $subscription = $this->em->getRepository(Subscription::class)->findOneBy(['stripeSubscriptionId' => 'sub_test_actif']);
        $this->assertNotNull($subscription, 'La ligne reste : historique des paiements.');
        $this->assertSame('canceled', $subscription->getStatus());
        $this->assertNotNull($subscription->getCanceledAt());
        $this->assertNull($this->reload($this->artist)->getFirstName(), 'Le compte est bien supprimé ensuite.');
    }

    public function testStripeEnPanne_RienNestModifie_LeMembrePeutReessayer(): void
    {
        $this->createSubscription($this->artist, 'sub_test_actif', 'active');
        $this->em->flush();
        $emailAvant = $this->artist->getEmail();

        FakeStripeHttpClient::install()->willRespond(500, ['error' => [
            'type'    => 'api_error',
            'message' => 'Erreur interne de Stripe',
        ]]);

        $this->deleteAccountThroughRgpdPage($this->artist, '/profil/rgpd');

        // Toujours connecté : la page RGPD s'affiche, avec le message.
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Votre compte n\'a pas été supprimé');

        $this->em->clear();
        $artist = $this->em->find(User::class, $this->artist->getId());
        $this->assertInstanceOf(User::class, $artist);
        $this->assertFalse($artist->isAnonymized());
        $this->assertSame($emailAvant, $artist->getEmail());
        $this->assertSame('Kemi', $artist->getFirstName());
        $this->assertSame('Kemi Adéola', $artist->getArtistProfile()?->getDisplayName());
        $this->assertFileExists($this->publicPath(self::AVATAR), 'La photo n\'est pas supprimée.');

        $subscription = $this->em->getRepository(Subscription::class)->findOneBy(['stripeSubscriptionId' => 'sub_test_actif']);
        $this->assertSame('active', $subscription?->getStatus());
    }

    private function reload(User $user): User
    {
        $this->em->clear();
        $fresh = $this->em->find(User::class, $user->getId());
        $this->assertInstanceOf(User::class, $fresh);
        $this->assertTrue($fresh->isAnonymized(), 'Le compte doit être anonymisé après la demande.');

        return $fresh;
    }

    private function reloadNotification(Notification $notification): Notification
    {
        $fresh = $this->em->find(Notification::class, $notification->getId());
        $this->assertInstanceOf(Notification::class, $fresh);

        return $fresh;
    }

    private function publicPath(string $relativePath): string
    {
        return static::getContainer()->getParameter('kernel.project_dir') . '/public/' . $relativePath;
    }

    private function createLive(string $title, string $when, LiveStatus $status): Live
    {
        $live = (new Live())
            ->setTitle($title)
            ->setScheduledAt(new \DateTime($when))
            ->setExternalUrl('https://example.com/live')
            ->setStatus($status)
            ->setHostedBy($this->other);
        $this->em->persist($live);

        return $live;
    }

    private function createConversation(User $a, User $b): Conversation
    {
        $conversation = new Conversation();
        foreach ([$a, $b] as $member) {
            $conversation->addParticipant((new ConversationParticipant())->setUser($member));
        }
        $this->em->persist($conversation);
        $this->em->flush();

        return $conversation;
    }

    private function createThread(ForumCategory $category, string $title, string $slug): ForumThread
    {
        $thread = (new ForumThread())
            ->setCategory($category)
            ->setAuthor($this->other)
            ->setTitle($title)
            ->setSlug($slug)
            ->setContent('Je cherche une adresse en Guadeloupe.');
        $this->em->persist($thread);

        return $thread;
    }

    /**
     * Notification reçue par Lina.
     *
     * @param array<string, mixed> $data
     */
    private function notify(NotificationType $type, string $entityType, ?int $entityId, array $data): Notification
    {
        $notification = (new Notification())
            ->setRecipient($this->other)
            ->setType($type)
            ->setRelatedEntityType($entityType)
            ->setRelatedEntityId($entityId)
            ->setData($data);
        $this->em->persist($notification);
        $this->em->flush();

        return $notification;
    }
}
