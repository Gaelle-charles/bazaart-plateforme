<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\Notification;
use App\Entity\User;
use App\Enum\NotificationType;
use App\Repository\NotificationRepository;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * NotificationMarkReadTest : marquer des notifications comme lues ne détache
 * plus que ces notifications, pas le reste de Doctrine.
 *
 * Contexte : après leur UPDATE DQL groupé, NotificationService::markAllAsRead()
 * et markReadForRelatedEntity() appelaient $em->clear(Notification::class).
 * En Doctrine ORM 3, clear() ne prend plus d'argument : l'appel vidait TOUT le
 * Unit of Work, et l'utilisateur connecté (comme toute entité déjà chargée)
 * était détaché pour la suite de la requête. Désormais, seules les notifications
 * que l'UPDATE vient de modifier sont détachées.
 *
 * Deux comptes : Lina, la lectrice connectée, et Kemi, qui lui écrit.
 *
 * SCÉNARIOS :
 *   1. markAllAsRead() : seules les notifications non lues de Lina sont détachées.
 *      Elles gardent en mémoire leur état d'avant (la page /notifications s'en
 *      sert), et une nouvelle lecture renvoie l'état de la base.
 *   2. markReadForRelatedEntity() : seules les notifications de cette
 *      conversation sont détachées.
 *   3. Page /notifications : les nouvelles sont mises en avant puis passent en
 *      lues ; Lina reste suivie par Doctrine jusqu'à la fin de la page.
 *   4. Page d'une conversation : la notification du message passe en lue, la
 *      page s'affiche, le badge disparaît, Lina reste suivie par Doctrine.
 *   5. Bouton « Tout marquer comme lu » : la notification arrivée depuis
 *      l'ouverture de la page passe en lue, Lina reste suivie par Doctrine.
 */
final class NotificationMarkReadTest extends AbstractE2ETestCase
{
    private User $reader;
    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        // Prénoms renseignés : c'est le nom public affiché dans la messagerie.
        $this->reader = $this->createRegularUser('lina.lectrice@test.fr')->setFirstName('Lina');
        $this->sender = $this->createRegularUser('kemi.adeola@test.fr')->setFirstName('Kemi');
        $this->em->flush();
    }

    // ─── 1. markAllAsRead() ──────────────────────────────────────────────────

    public function testMarkAllAsRead_DetacheSeulementLesNotificationsNonLuesDuMembre(): void
    {
        // Trois notifications déjà chargées (donc suivies par Doctrine) : une non
        // lue et une déjà lue pour Lina, une non lue pour Kemi.
        $unread      = $this->creerNotification($this->reader, 'conversation', 1);
        $alreadyRead = $this->creerNotification($this->reader, 'conversation', 2, read: true);
        $kemis       = $this->creerNotification($this->sender, 'conversation', 1);

        $this->notificationService()->markAllAsRead($this->reader);

        // Les deux comptes restent suivis (avant la correction, clear() les détachait).
        $this->assertTrue($this->em->contains($this->reader), 'Lina doit rester suivie par Doctrine.');
        $this->assertTrue($this->em->contains($this->sender), 'Kemi doit rester suivi par Doctrine.');

        // La notification modifiée par l'UPDATE est détachée, mais garde en mémoire
        // son état d'avant : la page /notifications s'en sert pour la mettre en avant.
        $this->assertFalse($this->em->contains($unread), 'La notification que l\'UPDATE a modifiée doit être détachée.');
        $this->assertFalse($unread->isRead());

        // Les autres n'ont pas changé en base : elles restent suivies, telles quelles.
        $this->assertTrue($this->em->contains($alreadyRead));
        $this->assertTrue($this->em->contains($kemis));
        $this->assertFalse($kemis->isRead());
        $this->assertFalse($this->estLueEnBase($kemis), 'La notification de Kemi ne doit pas être marquée lue.');

        // Relue, la notification de Lina donne l'état de la base : un nouvel objet,
        // lu, avec sa date de lecture.
        $fresh = $this->notificationRepository()->find($unread->getId());
        $this->assertInstanceOf(Notification::class, $fresh);
        $this->assertNotSame($unread, $fresh);
        $this->assertTrue($fresh->isRead());
        $this->assertNotNull($fresh->getReadAt());
    }

    // ─── 2. markReadForRelatedEntity() ───────────────────────────────────────

    public function testMarkReadForRelatedEntity_DetacheSeulementLesNotificationsDeLaConversation(): void
    {
        $thisConversation  = $this->creerNotification($this->reader, 'conversation', 1);
        $otherConversation = $this->creerNotification($this->reader, 'conversation', 2);
        // Même identifiant, mais un autre type d'entité : un sujet du forum.
        $forumThread       = $this->creerNotification($this->reader, 'forum_thread', 1);

        $count = $this->notificationService()->markReadForRelatedEntity($this->reader, 'conversation', 1);

        $this->assertSame(1, $count);
        $this->assertTrue($this->em->contains($this->reader), 'Lina doit rester suivie par Doctrine.');

        // Seule la notification de la conversation n° 1 est détachée…
        $this->assertFalse($this->em->contains($thisConversation));
        $this->assertTrue($this->estLueEnBase($thisConversation));

        // … les deux autres restent suivies et non lues, en mémoire comme en base.
        foreach ([$otherConversation, $forumThread] as $untouched) {
            $this->assertTrue($this->em->contains($untouched));
            $this->assertFalse($untouched->isRead());
            $this->assertFalse($this->estLueEnBase($untouched));
        }
    }

    // ─── 3. Page /notifications ──────────────────────────────────────────────

    public function testPageNotifications_MetEnAvantLesNouvelles_PuisLesMarqueLues(): void
    {
        $notification = $this->creerNotification($this->reader, 'conversation', 1);

        // La première requête du client réutilise le kernel (et donc l'EntityManager)
        // de ce test : on vide sa mémoire pour que la page recharge tout depuis la
        // base, comme une vraie visite.
        $this->em->clear();

        $this->loginAs($this->reader);
        $this->client->request('GET', '/notifications');

        $this->assertResponseIsSuccessful();
        // La notification arrivée avant la visite s'affiche encore comme non lue :
        // c'est le repère « nouveau » de cette visite.
        $this->assertSelectorCount(1, '.notif-item--unread');
        $this->assertMembreConnecteToujoursSuivi();

        // En base, elle est désormais lue…
        $this->assertTrue($this->estLueEnBase($notification));

        // … donc à la visite suivante, elle s'affiche comme lue.
        $this->client->request('GET', '/notifications');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('.notif-item--unread');
        $this->assertSelectorCount(1, '.notif-item--read');
    }

    // ─── 4. Page d'une conversation ──────────────────────────────────────────

    public function testPageConversation_MarqueLaNotificationDuMessageLue_EtSAffiche(): void
    {
        // Kemi écrit à Lina par le vrai formulaire : la conversation et la
        // notification « nouveau message » sont créées comme en production.
        $conversationUrl = $this->envoyerUnMessage($this->sender, $this->reader);
        $notification    = $this->seuleNotificationDe($this->reader);
        $this->assertFalse($this->estLueEnBase($notification));

        // Lina ouvre la conversation.
        $this->loginAs($this->reader);
        $this->client->request('GET', $conversationUrl);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.msg-conv-name', 'Kemi');
        $this->assertSelectorTextContains('.msg-bubble__author', 'Kemi');
        $this->assertMembreConnecteToujoursSuivi();

        // La notification du message est lue : le badge de la barre latérale
        // (rendu avec la classe sd-badge seulement s'il reste des non lues) a disparu.
        $this->assertTrue($this->estLueEnBase($notification));
        $this->assertSelectorNotExists('#notif-count.sd-badge');
    }

    // ─── 5. Bouton « Tout marquer comme lu » ─────────────────────────────────

    public function testBoutonToutMarquerCommeLu_MarqueLaNotificationArriveeDepuis(): void
    {
        $this->creerNotification($this->reader, 'conversation', 1);
        $this->em->clear();

        // Lina ouvre la page : le bouton s'affiche (la liste n'est pas vide).
        $this->loginAs($this->reader);
        $this->client->request('GET', '/notifications');
        $this->assertResponseIsSuccessful();
        $token = $this->getCsrfTokenFromHtml('form[action="/notifications/mark-all-read"] input[name="_token"]');
        $this->assertNotSame('', $token, 'Le bouton « Tout marquer comme lu » doit être affiché.');

        // Une nouvelle notification arrive pendant qu'elle est sur la page, puis
        // elle clique sur le bouton.
        $newOne = $this->creerNotification($this->reader, 'conversation', 2);
        $this->client->request('POST', '/notifications/mark-all-read', ['_token' => $token]);

        $this->assertResponseRedirects('/notifications');
        $this->assertMembreConnecteToujoursSuivi();
        $this->assertTrue($this->estLueEnBase($newOne));
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /**
     * Crée et enregistre une notification pour $recipient, liée à une entité.
     * Après le flush, Doctrine la suit (elle est dans son identity map), comme
     * une notification chargée pendant une requête.
     */
    private function creerNotification(
        User $recipient,
        string $relatedEntityType,
        int $relatedEntityId,
        bool $read = false,
    ): Notification {
        // getReference() renvoie le compte tel que Doctrine le suit déjà : $recipient
        // lui-même s'il est encore suivi, sinon l'objet rechargé par la dernière
        // requête, ou à défaut une référence vers lui. Un compte détaché (après un
        // clear() ou le redémarrage du kernel) ferait échouer le flush.
        $managedRecipient = $this->em->getReference(User::class, $recipient->getId());
        $this->assertInstanceOf(User::class, $managedRecipient);

        $notification = (new Notification())
            ->setRecipient($managedRecipient)
            ->setType($relatedEntityType === 'forum_thread' ? NotificationType::NewReply : NotificationType::NewMessage)
            ->setRelatedEntityType($relatedEntityType)
            ->setRelatedEntityId($relatedEntityId)
            ->setData(['senderName' => 'Kemi']);

        if ($read) {
            $notification->markAsRead();
        }

        $this->em->persist($notification);
        $this->em->flush();

        return $notification;
    }

    /**
     * Lit l'état de la notification directement en base (requête SQL), sans
     * passer par la mémoire de Doctrine : lue, avec sa date de lecture ?
     */
    private function estLueEnBase(Notification $notification): bool
    {
        $count = $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM notifications WHERE id = :id AND is_read = TRUE AND read_at IS NOT NULL',
            ['id' => $notification->getId()],
        );

        return (int) $count === 1;
    }

    /**
     * Vérifie qu'à la fin de la page, l'utilisateur connecté (celui du jeton de
     * sécurité, chargé pendant la requête) est toujours suivi par l'EntityManager
     * de cette requête. Avant la correction, le clear() le détachait.
     */
    private function assertMembreConnecteToujoursSuivi(): void
    {
        // Le kernel de la dernière requête n'est pas encore redémarré : son
        // conteneur donne l'EntityManager et le jeton de sécurité de la page.
        $container = static::getContainer();
        $user      = $container->get(TokenStorageInterface::class)->getToken()?->getUser();
        $this->assertInstanceOf(User::class, $user);

        /** @var EntityManagerInterface $em */
        $em = $container->get('doctrine.orm.entity_manager');
        $this->assertTrue($em->contains($user), 'Le membre connecté doit rester suivi par Doctrine pendant toute la page.');
    }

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
            'content' => 'Bonjour Lina, ton travail sur les affiches m\'intéresse.',
            '_token'  => $this->getCsrfTokenFromHtml('input[name="_token"]'),
        ]);
        $this->assertResponseRedirects();

        return (string) $this->client->getResponse()->headers->get('Location');
    }

    /** Relit en base la seule notification reçue par ce membre. */
    private function seuleNotificationDe(User $recipient): Notification
    {
        $notifications = $this->notificationRepository()->findBy(['recipient' => $recipient->getId()]);
        $this->assertCount(1, $notifications);

        return $notifications[0];
    }

    private function notificationService(): NotificationService
    {
        return static::getContainer()->get(NotificationService::class);
    }

    private function notificationRepository(): NotificationRepository
    {
        return static::getContainer()->get(NotificationRepository::class);
    }
}
