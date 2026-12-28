<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\Comment;
use App\Entity\Post;
use App\Entity\PostLike;
use Symfony\Component\DomCrawler\Crawler;

/**
 * RgpdExportTest — le fichier « Télécharger mes données » sur une vraie base.
 *
 * Le test unitaire de RgpdService travaille avec des dépôts simulés : il ne
 * prouve pas que les requêtes fonctionnent sur la base réelle (un nom de champ
 * erroné dans un findBy() ne se voit qu'ici). Ce test passe donc par la route
 * réelle /profil/rgpd/export, connecté comme le serait la personne.
 *
 * SCÉNARIOS :
 *   1. Une artiste avec prénom, nom, profil organisation, un post, un commentaire
 *      et un « j'aime » télécharge ses données : tout y figure, et les rubriques
 *      sans données (abonnements, réactions...) sont présentes et vides.
 *   2. La page « Mes données » annonce chaque rubrique du fichier (PAGE_WORDING).
 */
final class RgpdExportTest extends AbstractE2ETestCase
{
    /**
     * Rubrique du fichier → mots qui l'annoncent sur la page « Mes données ».
     * null : métadonnée du fichier, pas une donnée de la personne.
     *
     * Une rubrique ajoutée à l'export sans entrée ici fait échouer le test : il faut
     * alors l'annoncer sur la page (droit d'accès, art. 15), puis l'ajouter ici.
     */
    private const array PAGE_WORDING = [
        'export_date'          => null,
        'platform'             => null,
        'user'                 => 'votre compte',
        'artist_profile'       => 'vos profils artiste et structure',
        'organization_profile' => 'vos profils artiste et structure',
        'resources_submitted'  => 'vos ressources soumises',
        'resource_favorites'   => 'favoris',
        'resource_alert'       => 'alertes',
        'matching_views'       => 'les opportunités que vous avez consultées',
        'posts'                => 'vos posts',
        'comments'             => 'commentaires',
        'post_likes'           => '« j\'aime »',
        'messages_sent'        => 'vos messages envoyés',
        'forum_threads'        => 'votre activité sur le forum',
        'forum_replies'        => 'votre activité sur le forum',
        'forum_reactions'      => 'votre activité sur le forum',
        'notifications'        => 'vos notifications',
        'live_registrations'   => 'vos inscriptions aux lives',
        'course_enrollments'   => 'aux formations',
        'lesson_progress'      => 'avec votre progression',
        'course_proposals'     => 'vos propositions de formation',
        'course_payments'      => 'vos paiements',
        'subscriptions'        => 'votre abonnement',
        'creator_payout'       => 'vos coordonnées de versement (IBAN masqué, jour du dernier versement)',
        'atelier_candidatures' => 'vos candidatures de « Mon atelier » (avec leurs notes)',
    ];

    public function testExport_ContientIdentiteOrganisationEtActivite(): void
    {
        $this->purgeDatabase();

        $user = $this->createArtistUser('awa@test.fr');
        $user->setFirstName('Awa')->setLastName('Diallo');
        $this->createOrganizationProfile($user, 'Collectif Lakou');

        $post    = (new Post())->setAuthor($user)->setContent('Mon atelier ouvre samedi.');
        $comment = (new Comment())->setPost($post)->setAuthor($user)->setContent('Venez nombreux !');
        $this->em->persist($post);
        $this->em->persist($comment);
        $this->em->persist(new PostLike($post, $user));
        $this->em->flush();

        // La première requête réutilise l'EntityManager du test. On vide sa
        // mémoire pour que l'export relise tout depuis la base, comme en
        // production (sinon le compte en mémoire ignore son profil organisation).
        $this->em->clear();

        $this->loginAs($user);
        $this->client->request('GET', '/profil/rgpd/export');

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/json');

        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        // Identité et profil organisation : absents de l'export auparavant.
        $this->assertSame('Awa', $data['user']['firstName']);
        $this->assertSame('Diallo', $data['user']['lastName']);
        $this->assertSame('Collectif Lakou', $data['organization_profile']['name']);

        // Activité dans le fil.
        $this->assertCount(1, $data['posts']);
        $this->assertCount(1, $data['comments']);
        $this->assertSame('Venez nombreux !', $data['comments'][0]['content']);
        $this->assertCount(1, $data['post_likes']);
        $this->assertSame($post->getId(), $data['post_likes'][0]['postId']);

        // Rubriques sans données : présentes et vides (leurs requêtes ont tourné
        // sur la vraie base sans erreur).
        foreach (['forum_reactions', 'resource_favorites', 'matching_views',
                  'subscriptions', 'course_payments', 'course_proposals'] as $section) {
            $this->assertSame([], $data[$section], sprintf('Rubrique « %s »', $section));
        }
        $this->assertNull($data['resource_alert']);
    }

    /**
     * La page « Mes données » annonce chaque rubrique du fichier (relecture du
     * 28/12/2026). Avant, sa phrase « Ce fichier contient : … » oubliait les
     * candidatures de Mon atelier et leurs notes, les coordonnées de versement (avec le
     * jour du dernier versement, ADR-0044), les opportunités consultées, la progression
     * et les propositions de formation : on pouvait croire qu'elles n'y étaient pas.
     */
    public function testPageMesDonnees_AnnonceChaqueRubriqueDuFichier(): void
    {
        $this->purgeDatabase();
        $user = $this->createArtistUser('kemi@test.fr');
        $this->em->clear();
        $this->loginAs($user);

        $this->client->request('GET', '/profil/rgpd/export');
        $this->assertResponseIsSuccessful();
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $crawler = $this->client->request('GET', '/profil/rgpd');
        $this->assertResponseIsSuccessful();
        $sentence = $crawler->filter('.rgpd-card__desc')->reduce(
            static fn (Crawler $node): bool => str_starts_with(trim($node->text()), 'Ce fichier contient'),
        );
        $this->assertCount(1, $sentence, 'La carte « Exporter mes données » doit dire ce que contient le fichier.');
        // text() remplace les retours à la ligne du gabarit par des espaces simples.
        $pageText = $sentence->text();

        foreach (array_keys($data) as $section) {
            $this->assertArrayHasKey(
                $section,
                self::PAGE_WORDING,
                sprintf('Nouvelle rubrique « %s » dans l\'export : l\'annoncer sur la page « Mes données », puis l\'ajouter à PAGE_WORDING.', $section),
            );
            $wording = self::PAGE_WORDING[$section];
            if ($wording !== null) {
                $this->assertStringContainsString($wording, $pageText, sprintf('Rubrique « %s »', $section));
            }
        }
    }
}
