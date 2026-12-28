<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\Comment;
use App\Entity\Post;
use App\Entity\PostLike;

/**
 * RgpdExportTest — le fichier « Télécharger mes données » sur une vraie base.
 *
 * Le test unitaire de RgpdService travaille avec des dépôts simulés : il ne
 * prouve pas que les requêtes fonctionnent sur la base réelle (un nom de champ
 * erroné dans un findBy() ne se voit qu'ici). Ce test passe donc par la route
 * réelle /profil/rgpd/export, connecté comme le serait la personne.
 *
 * SCÉNARIO :
 *   Une artiste avec prénom, nom, profil organisation, un post, un commentaire
 *   et un « j'aime » télécharge ses données : tout y figure, et les rubriques
 *   sans données (abonnements, réactions...) sont présentes et vides.
 */
final class RgpdExportTest extends AbstractE2ETestCase
{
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
}
