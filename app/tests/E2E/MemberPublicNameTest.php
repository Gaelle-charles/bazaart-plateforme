<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\ArtistProfile;
use App\Entity\Comment;
use App\Entity\ForumCategory;
use App\Entity\ForumThread;
use App\Entity\Live;
use App\Entity\Notification;
use App\Entity\Post;
use App\Entity\User;
use App\Enum\NotificationType;
use App\Repository\NotificationRepository;
use App\Service\ForumService;
use Twig\Environment;

/**
 * MemberPublicNameTest — l'e-mail d'un membre n'apparaît plus nulle part.
 *
 * Décision de Gaëlle (« Appliquer partout ») : sur tout l'espace membre, un
 * membre apparaît sous son nom public (User::getPublicName()) : nom
 * d'affichage de son profil artiste, sinon nom de sa structure, sinon prénom.
 * Jamais son e-mail, même la partie avant le « @ » (« kemi.adeola »), qui
 * s'affichait auparavant au fil, dans la messagerie, aux lives et à l'accueil.
 *
 * Quatre comptes :
 *   - Kemi : artiste, nom d'affichage « Kemi Adéola » ;
 *   - Awa : membre sans profil artiste, connue par son prénom ;
 *   - Maëlys : anime un live, sans profil artiste ;
 *   - Lina : la lectrice connectée.
 *
 * SCÉNARIOS :
 *   1. Fil d'actualité : auteur d'un post et d'un commentaire
 *   2. Messagerie : liste, conversation, page « Démarrer une conversation »
 *   3. Notification d'un nouveau message : nom public, pas d'e-mail en base
 *   4. Ancienne notification (début d'e-mail en base) : plus affiché
 *   5. Notification d'une réponse au forum : ni nom ni e-mail en base
 *   6. Lives : liste et fiche montrent le nom de la personne qui anime
 *   7. E-mail de rappel d'un live : nom de la personne qui anime
 *   8. Accueil de l'espace membre : bonjour + derniers posts du fil
 *   9. Barre latérale de l'administration : nom public de l'admin
 */
final class MemberPublicNameTest extends AbstractE2ETestCase
{
    /** Débuts d'e-mail qui ne doivent apparaître sur aucune page testée. */
    private const EMAIL_STARTS = ['kemi.adeola', 'awa.diallo', 'maelys.hote', 'lina.lectrice'];

    private User $artist;
    private User $member;
    private User $host;
    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        $this->artist = $this->createArtistUser('kemi.adeola@test.fr')->setFirstName('Kemi');
        $this->artist->setArtistProfile((new ArtistProfile())->setDisplayName('Kemi Adéola'));
        $this->member = $this->createRegularUser('awa.diallo@test.fr')->setFirstName('Awa');
        $this->host   = $this->createArtistUser('maelys.hote@test.fr')->setFirstName('Maëlys');
        $this->reader = $this->createRegularUser('lina.lectrice@test.fr')->setFirstName('Lina');

        // Un post de l'artiste, commenté par la membre : sert au fil (1) et à
        // l'accueil de l'espace membre (8).
        $post = (new Post())
            ->setAuthor($this->artist)
            ->setContent('Je cherche un atelier partagé à Fort-de-France.');
        $comment = (new Comment())
            ->setPost($post)
            ->setAuthor($this->member)
            ->setContent('Il y en a un près du marché.');

        // Tout est enregistré AVANT la première requête : le client de test
        // redémarre le kernel entre deux requêtes.
        $this->em->persist($this->artist->getArtistProfile());
        $this->em->persist($post);
        $this->em->persist($comment);
        $this->em->flush();

        // On vide la mémoire de Doctrine, sinon la première requête reprendrait
        // le post tel qu'il est en mémoire, sans son commentaire (le lien n'est
        // posé que côté commentaire). Puis on recharge les quatre comptes.
        $this->em->clear();
        $this->artist = $this->recharger($this->artist);
        $this->member = $this->recharger($this->member);
        $this->host   = $this->recharger($this->host);
        $this->reader = $this->recharger($this->reader);
    }

    // ─── 1. Fil d'actualité ──────────────────────────────────────────────────

    public function testFil_AuteursDuPostEtDuCommentaire_NomPublic(): void
    {
        $this->loginAs($this->reader);
        $this->client->request('GET', '/community');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.feed-author-name', 'Kemi Adéola');
        $this->assertSelectorTextContains('.feed-comment-author', 'Awa');
        $this->assertAucunDebutDEMail();
    }

    // ─── 2. Messagerie ───────────────────────────────────────────────────────

    public function testMessagerie_ListeEtConversation_NomPublicDeLInterlocuteur(): void
    {
        $conversationUrl = $this->envoyerUnMessage($this->artist, $this->reader);

        // Côté lectrice : la liste de ses conversations…
        $this->loginAs($this->reader);
        $this->client->request('GET', '/messages');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.msg-body__name', 'Kemi Adéola');
        $this->assertAucunDebutDEMail();

        // … puis la conversation elle-même (en-tête et étiquette du message reçu).
        $this->client->request('GET', $conversationUrl);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.msg-conv-name', 'Kemi Adéola');
        $this->assertSelectorTextContains('.msg-bubble__author', 'Kemi Adéola');
        $this->assertAucunDebutDEMail();
    }

    public function testMessagerie_DemarrerUneConversation_NomPublicDuDestinataire(): void
    {
        $this->loginAs($this->reader);
        $this->client->request('GET', '/messages/new/' . $this->artist->getId());

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.new-conv-header__title', 'Démarrer une conversation avec Kemi Adéola');
        $this->assertAucunDebutDEMail();
    }

    // ─── 3. Notification d'un nouveau message ────────────────────────────────

    public function testNotificationMessage_NomPublicDeLExpediteur_SansEMailEnBase(): void
    {
        $this->envoyerUnMessage($this->artist, $this->reader);

        $this->loginAs($this->reader);
        $this->client->request('GET', '/notifications');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.notif-item__text', 'Nouveau message de Kemi Adéola');
        $this->assertAucunDebutDEMail();

        // En base non plus, la notification ne garde rien de l'e-mail.
        $data = $this->seuleNotificationDe($this->reader, NotificationType::NewMessage)->getData() ?? [];
        $this->assertSame(['senderName' => 'Kemi Adéola'], $data);
    }

    // ─── 4. Ancienne notification ────────────────────────────────────────────

    public function testAncienneNotification_DebutDEMailEnBase_NEstPlusAffiche(): void
    {
        // Notification créée avant le changement : elle ne connaît que le début
        // de l'e-mail de l'expéditeur. La page ne doit plus le montrer.
        $old = (new Notification())
            ->setRecipient($this->reader)
            ->setType(NotificationType::NewMessage)
            ->setData(['senderEmail' => 'kemi.adeola']);
        $this->em->persist($old);
        $this->em->flush();

        $this->loginAs($this->reader);
        $this->client->request('GET', '/notifications');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.notif-item__text', 'Vous avez reçu un nouveau message privé.');
        $this->assertAucunDebutDEMail();
    }

    // ─── 5. Notification d'une réponse au forum ──────────────────────────────

    public function testNotificationForum_ReponseAUnSujet_SansNomNiEMailEnBase(): void
    {
        $category = (new ForumCategory())
            ->setName('Général')
            ->setSlug('general')
            ->setDescription('Catégorie de test')
            ->setOrderPosition(0)
            ->setIsActive(true);
        $thread = (new ForumThread())
            ->setCategory($category)
            ->setAuthor($this->reader)
            ->setTitle('Une imprimerie à conseiller ?')
            ->setSlug('une-imprimerie-a-conseiller')
            ->setContent('Je cherche une imprimerie pour des affiches.');
        $this->em->persist($category);
        $this->em->persist($thread);
        $this->em->flush();

        /** @var ForumService $forum */
        $forum = static::getContainer()->get(ForumService::class);
        $forum->addReply($this->artist, $thread, ['content' => 'Essaie celle du Lamentin.']);

        // Seul le titre du sujet est gardé : ni le nom ni l'e-mail de l'auteur de
        // la réponse, qui ne sont affichés nulle part.
        $data = $this->seuleNotificationDe($this->reader, NotificationType::NewReply)->getData();
        $this->assertSame(['threadTitle' => 'Une imprimerie à conseiller ?'], $data);
    }

    // ─── 6. Lives ────────────────────────────────────────────────────────────

    public function testLives_ListeEtFiche_NomPublicDeLaPersonneQuiAnime(): void
    {
        $live = $this->creerUnLive();

        $this->loginAs($this->reader);
        $this->client->request('GET', '/lives');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.lv-card__meta', 'Animé par Maëlys');
        $this->assertAucunDebutDEMail();

        $this->client->request('GET', '/lives/' . $live->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Maëlys', (string) $this->client->getResponse()->getContent());
        $this->assertAucunDebutDEMail();
    }

    // ─── 7. E-mail de rappel d'un live ───────────────────────────────────────

    public function testRappelDeLive_EMail_NomPublicDeLaPersonneQuiAnime(): void
    {
        $live = $this->creerUnLive();

        // Même contexte que LiveService::sendReminderEmail().
        /** @var Environment $twig */
        $twig    = static::getContainer()->get('twig');
        $context = ['live' => $live, 'user' => $this->reader, 'subject' => 'Rappel'];

        foreach (['emails/live_reminder.html.twig', 'emails/live_reminder.txt.twig'] as $template) {
            $body = $twig->render($template, $context);
            $this->assertStringContainsString('Maëlys', $body, $template);
            // Seul le début d'e-mail de la personne qui anime est vérifié : la
            // formule « Bonjour … » salue la destinataire avec le sien, qu'elle
            // est seule à voir.
            $this->assertStringNotContainsString('maelys.hote', $body, $template);
        }
    }

    // ─── 8. Accueil de l'espace membre ───────────────────────────────────────

    public function testAccueilEspaceMembre_BonjourEtDerniersPosts_NomPublic(): void
    {
        $this->loginAs($this->member);
        $this->client->request('GET', '/dashboard');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.db-hello__title', 'Awa');
        $this->assertSelectorTextContains('.db-post-row__name', 'Kemi Adéola');
        $this->assertAucunDebutDEMail();
    }

    // ─── 9. Administration ───────────────────────────────────────────────────

    public function testAdministration_BarreLaterale_NomPublicDeLAdmin(): void
    {
        $admin = $this->createAdminUser('nadia.admin@test.fr')->setFirstName('Nadia');
        $this->em->flush();

        $this->loginAs($admin);
        $this->client->request('GET', '/admin');

        $this->assertResponseIsSuccessful();
        // Les listes de l'administration montrent les e-mails (nécessaires pour
        // gérer les comptes) : on ne vérifie que le nom affiché en bas à gauche.
        $this->assertSelectorTextContains('.sd-user__name', 'Nadia');
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /**
     * Envoie un premier message par le vrai formulaire et renvoie l'adresse
     * de la conversation créée (le formulaire y redirige).
     */
    private function envoyerUnMessage(User $author, User $recipient): string
    {
        $this->loginAs($author);
        $this->client->request('GET', '/messages/new/' . $recipient->getId());
        $this->assertResponseIsSuccessful();

        $this->client->request('POST', '/messages/new/' . $recipient->getId(), [
            'content' => 'Bonjour, ton travail sur les affiches m\'intéresse.',
            '_token'  => $this->getCsrfTokenFromHtml('input[name="_token"]'),
        ]);
        $this->assertResponseRedirects();

        return (string) $this->client->getResponse()->headers->get('Location');
    }

    /** Live planifié demain, animé par Maëlys. */
    private function creerUnLive(): Live
    {
        $live = (new Live())
            ->setTitle('Financer son premier album')
            ->setDescription('Subventions, résidences et financement participatif.')
            ->setScheduledAt(new \DateTime('+1 day'))
            ->setExternalUrl('https://example.com/live')
            ->setHostedBy($this->host);
        $this->em->persist($live);
        $this->em->flush();

        return $live;
    }

    private function recharger(User $user): User
    {
        $fresh = $this->em->find(User::class, $user->getId());
        $this->assertInstanceOf(User::class, $fresh);

        return $fresh;
    }

    /** Relit en base la seule notification de ce type reçue par ce membre. */
    private function seuleNotificationDe(User $recipient, NotificationType $type): Notification
    {
        $this->em->clear();

        /** @var NotificationRepository $repository */
        $repository    = static::getContainer()->get(NotificationRepository::class);
        $notifications = $repository->findBy(['recipient' => $recipient->getId(), 'type' => $type]);
        $this->assertCount(1, $notifications);

        return $notifications[0];
    }

    /** Aucun début d'e-mail des quatre comptes sur la dernière page affichée. */
    private function assertAucunDebutDEMail(): void
    {
        $html = (string) $this->client->getResponse()->getContent();
        foreach (self::EMAIL_STARTS as $emailStart) {
            $this->assertStringNotContainsString($emailStart, $html,
                sprintf('Le début d\'e-mail « %s » ne doit apparaître nulle part sur la page.', $emailStart));
        }
    }
}
