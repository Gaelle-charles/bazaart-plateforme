<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\Article;
use App\Entity\ArtistProfile;
use App\Entity\Comment;
use App\Entity\Post;
use App\Entity\User;
use App\Enum\ArticleStatus;
use App\Repository\UserRepository;

/**
 * AnonymizedArtistProfileTest — le profil d'un compte supprimé ne s'affiche plus.
 *
 * Contexte : une demande de suppression de compte (espace RGPD, /profil/rgpd)
 * ne supprime pas la ligne users, elle l'ANONYMISE (RgpdService::anonymizeUser()).
 * Le profil artiste reste donc en base, vidé de ses données personnelles
 * (ADR-0041, testé dans AccountDeletionTest) ; c'est l'affichage qui doit
 * s'abstenir de le montrer (règle : ArtistProfile::isPubliclyVisible() et
 * ArtistProfileRepository).
 *
 * Chaque test passe par le VRAI parcours de suppression (page RGPD, formulaire,
 * jeton CSRF), puis regarde le site avec les yeux d'un autre membre.
 *
 * Le visiteur est un admin : l'annuaire est réservé aux abonnés et aux admins
 * (FreemiumVoter). Un admin y a toujours accès, ce qui rend le test indépendant
 * des règles d'abonnement et d'essai gratuit.
 *
 * SCÉNARIOS :
 *   1. L'annuaire n'affiche plus l'artiste supprimé mais garde les autres
 *   2. La page publique de l'artiste supprimé répond 404
 *   3. La page publique d'un artiste actif reste accessible (non-régression)
 *   4. Le fil garde le post et le commentaire, sans le nom de scène
 *   5. Un article consacré à l'artiste reste en ligne, sans sa fiche ni le lien
 */
final class AnonymizedArtistProfileTest extends AbstractE2ETestCase
{
    /** Nom de scène de l'artiste qui supprime son compte. */
    private const DELETED_NAME = 'Kemi Adéola';

    /** Nom de scène d'un artiste qui garde son compte (témoin). */
    private const ACTIVE_NAME = 'Sena Mensah';

    private ArtistProfile $deletedProfile;
    private ArtistProfile $activeProfile;
    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        // Tous les comptes sont créés AVANT la première requête HTTP : le client
        // de test redémarre le kernel entre deux requêtes, on évite ainsi de
        // mélanger les EntityManager de deux kernels.
        $this->deletedProfile = $this->createArtistWithProfile('kemi@test.fr', self::DELETED_NAME);
        $this->activeProfile  = $this->createArtistWithProfile('sena@test.fr', self::ACTIVE_NAME);
        $this->viewer         = $this->createAdminUser('visiteur@test.fr');
    }

    // ─── 1. Annuaire ─────────────────────────────────────────────────────────

    public function testAnnuaire_CompteAnonymise_NAffichePlusLArtiste(): void
    {
        $this->deleteAccountThroughRgpdPage($this->deletedProfile->getUser());

        $this->loginAs($this->viewer);
        $crawler = $this->client->request('GET', '/profile/artist/directory');

        $this->assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertStringNotContainsString(self::DELETED_NAME, $html,
            'Le nom de scène d\'un compte supprimé ne doit plus figurer dans l\'annuaire.');
        $this->assertStringContainsString(self::ACTIVE_NAME, $html,
            'Les autres artistes restent dans l\'annuaire.');

        // Ni carte ni lien vers la page de l'artiste supprimé ; celle du témoin reste.
        $this->assertCount(0, $crawler->filter($this->profileLinkSelector($this->deletedProfile)));
        $this->assertCount(1, $crawler->filter($this->profileLinkSelector($this->activeProfile)));

        // Le compteur de l'en-tête ne compte plus l'artiste supprimé.
        $this->assertStringContainsString('1 artiste inscrit', $html);
    }

    // ─── 2. Page publique d'un compte supprimé ───────────────────────────────

    public function testPagePublique_CompteAnonymise_Repond404(): void
    {
        $this->deleteAccountThroughRgpdPage($this->deletedProfile->getUser());

        $this->loginAs($this->viewer);
        $this->client->request('GET', sprintf('/profile/artist/%d', $this->deletedProfile->getId()));

        // 404, comme pour un profil qui n'a jamais existé.
        $this->assertResponseStatusCodeSame(404);
    }

    // ─── 3. Non-régression : un artiste actif reste visible ─────────────────

    public function testPagePublique_CompteActif_ResteAccessible(): void
    {
        $this->deleteAccountThroughRgpdPage($this->deletedProfile->getUser());

        $this->loginAs($this->viewer);
        $this->client->request('GET', sprintf('/profile/artist/%d', $this->activeProfile->getId()));

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h2.ap-hero__name', self::ACTIVE_NAME);
    }

    // ─── 4. Fil d'actualité ──────────────────────────────────────────────────

    public function testFil_CompteAnonymise_GardeLesContenusSansLeNomDeScene(): void
    {
        // Un post de l'artiste témoin, commenté par l'artiste qui va partir,
        // et un post de l'artiste qui va partir.
        $activePost = $this->createPost($this->activeProfile->getUser(), 'Qui vient au vernissage samedi ?');
        $this->createComment($activePost, $this->deletedProfile->getUser(), 'Moi, avec plaisir !');
        $this->createPost($this->deletedProfile->getUser(), 'Ma nouvelle série de toiles est prête.');

        $this->deleteAccountThroughRgpdPage($this->deletedProfile->getUser());

        $this->loginAs($this->viewer);
        $this->client->request('GET', '/community');

        $this->assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();

        // Les contenus restent (c'est le principe de l'anonymisation)…
        $this->assertStringContainsString('Ma nouvelle série de toiles est prête.', $html);
        $this->assertStringContainsString('Moi, avec plaisir !', $html);
        // … mais le nom de scène n'apparaît plus ni sur le post ni sur le commentaire.
        $this->assertStringNotContainsString(self::DELETED_NAME, $html,
            'Le fil ne doit plus rattacher les contenus au nom de scène d\'un compte supprimé.');
        // Le nom de l'artiste témoin, lui, s'affiche toujours.
        $this->assertStringContainsString(self::ACTIVE_NAME, $html);
    }

    // ─── 5. Article consacré à l'artiste ─────────────────────────────────────

    public function testArticle_ArtistePresenteAnonymise_SansFicheNiLien(): void
    {
        $article = (new Article())
            ->setTitle('Portrait : la peinture comme mémoire')
            ->setSlug('portrait-la-peinture-comme-memoire')
            ->setContent('<p>Rencontre avec une peintre de la diaspora.</p>')
            ->setAuthor($this->viewer)
            ->setStatus(ArticleStatus::Published)
            ->setPublishedAt(new \DateTime('-1 day'))
            ->setFeaturedArtist($this->deletedProfile);
        $this->em->persist($article);
        $this->em->flush();

        $this->deleteAccountThroughRgpdPage($this->deletedProfile->getUser());

        // Page de l'article : publique, pas besoin d'être connecté.
        $crawler = $this->client->request('GET', '/articles/portrait-la-peinture-comme-memoire');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Portrait : la peinture comme mémoire');
        // Plus de fiche artiste ni de lien « Voir sur BazaArt » (il mènerait à une 404).
        $this->assertCount(0, $crawler->filter('a.art-artist-link'));
        $this->assertStringNotContainsString(self::DELETED_NAME, (string) $this->client->getResponse()->getContent());

        // Liste du média : l'artiste n'est plus proposé dans le filtre « par artiste ».
        $this->client->request('GET', '/articles');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString(self::DELETED_NAME, (string) $this->client->getResponse()->getContent());
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Crée un artiste et son profil, avec les données que l'annuaire affiche.
     */
    private function createArtistWithProfile(string $email, string $displayName): ArtistProfile
    {
        $user = $this->createArtistUser($email);

        $profile = (new ArtistProfile())
            ->setDisplayName($displayName)
            ->setBio('Peintre, entre Pointe-à-Pitre et Lagos.')
            ->setLocation('Guadeloupe')
            ->setWebsiteUrl('https://exemple.test/' . strtolower(explode(' ', $displayName)[0]));
        // setArtistProfile() renseigne aussi le côté propriétaire (ArtistProfile::$user).
        $user->setArtistProfile($profile);

        $this->em->persist($profile);
        $this->em->flush();

        return $profile;
    }

    private function createPost(User $author, string $content): Post
    {
        $post = (new Post())->setAuthor($author)->setContent($content);
        $this->em->persist($post);
        $this->em->flush();

        return $post;
    }

    private function createComment(Post $post, User $author, string $content): void
    {
        $comment = (new Comment())->setPost($post)->setAuthor($author)->setContent($content);
        $this->em->persist($comment);
        $this->em->flush();
    }

    /**
     * Supprime le compte comme le ferait la personne : connexion, page RGPD,
     * formulaire « Supprimer mon compte » avec son jeton CSRF.
     *
     * Vérifie au passage que le compte est bien anonymisé en base (sinon la
     * suite du test ne prouverait rien).
     */
    private function deleteAccountThroughRgpdPage(User $user): void
    {
        $this->loginAs($user);
        $this->client->request('GET', '/profil/rgpd');
        $this->assertResponseIsSuccessful();

        $token = $this->getCsrfTokenFromHtml('#form-delete-account input[name="_token"]');
        $this->assertNotSame('', $token, 'Le formulaire de suppression doit porter un jeton CSRF.');

        $this->client->request('POST', '/profil/rgpd/delete-request', ['_token' => $token]);
        // RgpdController::deleteRequest() déconnecte puis renvoie vers l'accueil.
        $this->assertResponseRedirects('/');

        /** @var UserRepository $users */
        $users    = static::getContainer()->get(UserRepository::class);
        $reloaded = $users->find($user->getId());
        $this->assertNotNull($reloaded);
        $this->assertTrue($reloaded->isAnonymized(), 'Le compte doit être anonymisé après la demande.');
    }

    /** Sélecteur CSS d'un lien vers la page publique d'un profil. */
    private function profileLinkSelector(ArtistProfile $profile): string
    {
        return sprintf('a[href="/profile/artist/%d"]', $profile->getId());
    }
}
