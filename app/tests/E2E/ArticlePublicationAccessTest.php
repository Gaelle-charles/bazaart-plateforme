<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\Article;
use App\Entity\User;
use App\Enum\ArticleStatus;

/**
 * ArticlePublicationAccessTest — seuls les admins publient des articles.
 *
 * Décision de Gaëlle (décembre 2026) : pour l'instant, écrire, modifier ou
 * supprimer un article est réservé aux admins. C'est déjà ce que fait
 * ArticleController (#[IsGranted('ROLE_ADMIN')] sur new, edit, delete et my) ;
 * ce test empêche que la règle saute sans que personne ne s'en aperçoive.
 * Si un jour des membres peuvent proposer des articles, ce test changera.
 *
 * SCÉNARIOS :
 *   1. Une artiste connectée ne peut ni ouvrir le formulaire, ni modifier,
 *      ni supprimer un article (403)
 *   2. Une admin ouvre le formulaire d'écriture
 *   3. Le bouton « Écrire un article » n'est montré qu'aux admins
 */
final class ArticlePublicationAccessTest extends AbstractE2ETestCase
{
    private User $artist;
    private User $admin;
    private Article $article;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        $this->artist = $this->createArtistUser('artiste@test.fr');
        $this->admin  = $this->createAdminUser('admin@test.fr');

        $this->article = (new Article())
            ->setTitle('Résidences : le calendrier de l\'hiver')
            ->setSlug('residences-le-calendrier-de-l-hiver')
            ->setContent('<p>Les appels à candidatures de la saison.</p>')
            ->setAuthor($this->admin)
            ->setStatus(ArticleStatus::Published)
            ->setPublishedAt(new \DateTime('-1 day'));
        $this->em->persist($this->article);
        $this->em->flush();
    }

    // ─── 1. Membre non admin : refusé partout ───────────────────────────────

    public function testArtiste_NePeutNiEcrireNiModifierNiSupprimer(): void
    {
        $this->loginAs($this->artist);
        $id = $this->article->getId();

        $this->client->request('GET', '/articles/new');
        $this->assertResponseStatusCodeSame(403, 'Écrire un article est réservé aux admins.');

        $this->client->request('GET', sprintf('/articles/%d/edit', $id));
        $this->assertResponseStatusCodeSame(403, 'Modifier un article est réservé aux admins.');

        $this->client->request('POST', sprintf('/articles/%d/delete', $id));
        $this->assertResponseStatusCodeSame(403, 'Supprimer un article est réservé aux admins.');
    }

    // ─── 2. Admin : accès au formulaire ─────────────────────────────────────

    public function testAdmin_OuvreLeFormulaireDEcriture(): void
    {
        $this->loginAs($this->admin);
        $this->client->request('GET', '/articles/new');

        $this->assertResponseIsSuccessful();
    }

    // ─── 3. Bouton « Écrire un article » ────────────────────────────────────

    public function testBoutonEcrire_MontreSeulementAuxAdmins(): void
    {
        $this->loginAs($this->artist);
        $crawler = $this->client->request('GET', '/articles');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('a[href="/articles/new"]'),
            'Une artiste ne doit pas voir le bouton « Écrire un article ».');

        $this->loginAs($this->admin);
        $crawler = $this->client->request('GET', '/articles');
        $this->assertResponseIsSuccessful();
        $this->assertGreaterThan(0, $crawler->filter('a[href="/articles/new"]')->count(),
            'Une admin voit le bouton « Écrire un article ».');
    }
}
