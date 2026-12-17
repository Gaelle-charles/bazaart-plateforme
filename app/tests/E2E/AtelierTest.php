<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\OpportunityApplication;
use App\Entity\Resource;
use App\Entity\ResourceType;
use App\Entity\User;
use App\Enum\ApplicationStage;
use App\Enum\ResourceStatus;

/**
 * AtelierTest — parcours fonctionnels de « Mon atelier » (ADR-0040, lot 1).
 *
 * Couvre :
 *   - les droits d'accès (anonyme, compte sans profil artiste, autre artiste) ;
 *   - le rendu de toutes les pages, la visite guidée et la tuile du tableau de bord ;
 *   - le cœur fusionné avec l'atelier (ajout, retrait, confirmation, mode=add du swipe)
 *     et la redirection permanente de l'ancienne page « Mes favoris » ;
 *   - la candidature extérieure (validation, lien dangereux refusé) ;
 *   - le glisser-déposer, le menu d'étape mobile, les notes enregistrées
 *     automatiquement et la suppression, avec leurs jetons CSRF.
 *
 * @group e2e
 * @group atelier
 */
class AtelierTest extends AbstractE2ETestCase
{
    private User $artist;
    private User $otherArtist;
    private Resource $resource;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        $this->artist      = $this->createArtistUser('amara@test.fr');
        $this->otherArtist = $this->createArtistUser('wendie@test.fr');

        $type = (new ResourceType())->setName('Résidence');
        $this->em->persist($type);
        $this->resource = (new Resource())
            ->setTitle('Résidence de création 2027')
            ->setDescription('Résidence de deux mois pour artistes de la diaspora.')
            ->setResourceType($type)
            ->setStatus(ResourceStatus::Published)
            ->setDeadline(new \DateTime('+20 days'))
            // Toute ressource a un auteur (colonne NOT NULL) : ici l'équipe Bazaart.
            ->setSubmittedBy($this->createAdminUser());
        $this->em->persist($this->resource);
        $this->em->flush();
    }

    // ═════════════════════════════════════════════════════════════════════
    // Accès
    // ═════════════════════════════════════════════════════════════════════

    public function testAnonymousIsRedirectedToLogin(): void
    {
        $this->client->request('GET', '/atelier');

        $this->assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testAccountWithoutArtistProfileIsForbidden(): void
    {
        $this->loginAs($this->createRegularUser());
        $this->client->request('GET', '/atelier');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAnotherArtistCannotOpenOrChangeMyApplication(): void
    {
        $application = $this->external($this->artist, 'Bourse d\'écriture');

        $this->loginAs($this->otherArtist);
        $this->client->request('GET', '/atelier/candidatures/' . $application->getId());
        $this->assertResponseStatusCodeSame(403);

        // Même avec un jeton CSRF valide (le sien), l'autre artiste ne déplace rien.
        $this->postJson('/atelier/candidatures/' . $application->getId() . '/deplacer', ['stage' => 'submitted', 'orderedIds' => []], $this->ajaxToken());
        $this->assertResponseStatusCodeSame(403);
        $this->postJson('/atelier/candidatures/' . $application->getId() . '/notes', ['notes' => 'pirate'], $this->ajaxToken());
        $this->assertResponseStatusCodeSame(403);

        $this->em->clear();
        $reloaded = $this->em->getRepository(OpportunityApplication::class)->find($application->getId());
        self::assertSame(ApplicationStage::ToStudy, $reloaded?->getStage());
        self::assertNull($reloaded?->getNotes());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Pages
    // ═════════════════════════════════════════════════════════════════════

    public function testAllPagesRenderForAnArtist(): void
    {
        $catalogue = $this->catalogue($this->artist);
        $external  = $this->external($this->artist, 'Résidence Villa Caraïbes');
        $this->loginAs($this->artist);

        $crawler = $this->client->request('GET', '/atelier');
        $this->assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('.at-check'), 'La checklist « Bien démarrer » compte 3 étapes.');

        $crawler = $this->client->request('GET', '/atelier/candidatures');
        $this->assertResponseIsSuccessful();
        // 3 étapes ouvertes + les 3 sous-zones de la colonne Résultats (acceptée, refusée, abandonnée).
        self::assertCount(6, $crawler->filter('#at-board [data-at-drop]'), 'Une zone de dépôt par étape.');
        self::assertCount(2, $crawler->filter('#at-board [data-at-drag]'));

        // Filtre « Extérieures » : seule la candidature trouvée ailleurs reste.
        $crawler = $this->client->request('GET', '/atelier/candidatures?origine=exterieure');
        self::assertCount(1, $crawler->filter('#at-board [data-at-drag]'));

        $this->client->request('GET', '/atelier/candidatures/nouvelle');
        $this->assertResponseIsSuccessful();
        $this->client->request('GET', '/atelier/candidatures/' . $catalogue->getId());
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h2', 'Résidence de création 2027');
        $this->client->request('GET', '/atelier/candidatures/' . $external->getId());
        $this->assertResponseIsSuccessful();
    }

    public function testGuidedTourIsShownOnceThenMarkedAsSeen(): void
    {
        $this->loginAs($this->artist);
        $crawler = $this->client->request('GET', '/atelier');
        self::assertCount(1, $crawler->filter('#at-tour'));
        self::assertCount(3, $crawler->filter('.at-tour__step'));

        $this->client->request('POST', '/atelier/visite-guidee/vue', [], [], [
            'HTTP_X_CSRF_TOKEN'     => (string) $crawler->filter('meta[name="atelier-csrf"]')->attr('content'),
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);
        $this->assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/atelier');
        self::assertCount(0, $crawler->filter('#at-tour'));
    }

    public function testDashboardShowsTheAtelierTile(): void
    {
        $this->external($this->artist, 'Bourse d\'écriture', new \DateTimeImmutable('+3 days'));
        $this->loginAs($this->artist);

        $crawler = $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.db-atelier'));
        self::assertStringContainsString('Bourse d\'écriture', $crawler->filter('.db-atelier')->text());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Cœur et anciens favoris
    // ═════════════════════════════════════════════════════════════════════

    public function testOldFavoritesPageRedirectsPermanentlyToTheAtelier(): void
    {
        $this->loginAs($this->artist);
        $this->client->request('GET', '/resources/favorites');

        $this->assertResponseRedirects('/atelier/candidatures', 301);
    }

    public function testHeartAddsThenRemovesAnApplicationWithoutWork(): void
    {
        $this->loginAs($this->artist);

        $data = $this->toggleHeart();
        self::assertTrue($data['favorited']);
        self::assertSame(1, $data['count']);
        self::assertNotNull($this->findApplication($this->artist));

        // Sans travail dessus, un second clic retire sans confirmation.
        $data = $this->toggleHeart();
        self::assertFalse($data['favorited']);
        self::assertNull($this->findApplication($this->artist));
    }

    public function testRemovingAnApplicationWithNotesNeedsConfirmation(): void
    {
        $application = $this->catalogue($this->artist);
        $application->setNotes('Portfolio à mettre à jour');
        $this->em->flush();
        $this->loginAs($this->artist);

        $data = $this->toggleHeart();
        self::assertTrue($data['needsConfirmation'] ?? false);
        self::assertTrue($data['favorited'], 'Rien n\'est retiré tant que l\'artiste n\'a pas confirmé.');
        self::assertNotNull($this->findApplication($this->artist));

        $data = $this->toggleHeart(['confirm' => '1']);
        self::assertFalse($data['favorited']);
        self::assertNull($this->findApplication($this->artist));
    }

    public function testSwipeModeAddNeverRemoves(): void
    {
        $this->catalogue($this->artist);
        $this->loginAs($this->artist);

        $data = $this->toggleHeart(['mode' => 'add']);

        self::assertTrue($data['favorited']);
        self::assertSame(1, $this->em->getRepository(OpportunityApplication::class)->count(['user' => $this->artist]));
    }

    // ═════════════════════════════════════════════════════════════════════
    // Candidature extérieure
    // ═════════════════════════════════════════════════════════════════════

    public function testExternalApplicationIsValidatedThenCreated(): void
    {
        $this->loginAs($this->artist);
        $this->client->request('GET', '/atelier/candidatures/nouvelle');
        $token = $this->getCsrfTokenFromHtml('form input[name="_token"]');

        // Sans titre et avec un lien javascript: : refusé, rien n'est créé.
        $this->client->request('POST', '/atelier/candidatures/nouvelle', [
            '_token' => $token, 'title' => '', 'url' => 'javascript:alert(1)', 'stage' => 'to_study',
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorExists('.at-errors');
        self::assertSame(0, $this->em->getRepository(OpportunityApplication::class)->count([]));

        $this->client->request('POST', '/atelier/candidatures/nouvelle', [
            '_token'           => $token,
            'title'            => 'Résidence Villa Caraïbes',
            'organization'     => 'Fondation Clément',
            'url'              => 'www.exemple.fr/appel',
            'personalDeadline' => '2027-03-01',
            'stage'            => 'in_preparation',
        ]);
        $this->assertResponseRedirects();

        $application = $this->findApplication($this->artist);
        self::assertNotNull($application);
        self::assertTrue($application->isExternal());
        self::assertSame('https://www.exemple.fr/appel', $application->getExternalUrl());
        self::assertSame(ApplicationStage::InPreparation, $application->getStage());
        self::assertSame('2027-03-01', $application->getPersonalDeadline()?->format('Y-m-d'));
    }

    public function testExternalApplicationRequiresCsrf(): void
    {
        $this->loginAs($this->artist);
        $this->client->request('POST', '/atelier/candidatures/nouvelle', ['_token' => 'faux', 'title' => 'Appel']);

        $this->assertResponseRedirects('/atelier/candidatures/nouvelle');
        self::assertSame(0, $this->em->getRepository(OpportunityApplication::class)->count([]));
    }

    // ═════════════════════════════════════════════════════════════════════
    // Kanban, liste mobile, notes, suppression
    // ═════════════════════════════════════════════════════════════════════

    public function testDragAndDropMovesTheCardAndChecksCsrf(): void
    {
        $alreadySubmitted = $this->external($this->artist, 'Bourse d\'écriture');
        $alreadySubmitted->changeStage(ApplicationStage::Submitted, new \DateTimeImmutable());
        $moved = $this->catalogue($this->artist);
        $this->em->flush();
        $this->loginAs($this->artist);
        $url = '/atelier/candidatures/' . $moved->getId() . '/deplacer';

        $this->postJson($url, ['stage' => 'submitted', 'orderedIds' => []], 'mauvais-jeton');
        $this->assertResponseStatusCodeSame(403);

        $token = $this->ajaxToken();
        $this->postJson($url, ['stage' => 'gagnee', 'orderedIds' => []], $token);
        $this->assertResponseStatusCodeSame(400);

        // La carte est lâchée SOUS la candidature déjà déposée.
        $this->postJson($url, ['stage' => 'submitted', 'orderedIds' => [$alreadySubmitted->getId(), $moved->getId()]], $token);
        $this->assertResponseIsSuccessful();
        $json = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('Déposée', $json['stageLabel'] ?? null);

        $this->em->clear();
        $repository = $this->em->getRepository(OpportunityApplication::class);
        $moved      = $repository->find($moved->getId());
        self::assertSame(ApplicationStage::Submitted, $moved?->getStage());
        self::assertNotNull($moved?->getSubmittedAt());
        self::assertSame(1, $moved?->getPosition());
        self::assertSame(0, $repository->find($alreadySubmitted->getId())?->getPosition());
    }

    public function testStageMenuChangesTheStageAndBlocksOpenRedirects(): void
    {
        $application = $this->catalogue($this->artist);
        $this->loginAs($this->artist);
        $crawler = $this->client->request('GET', '/atelier/candidatures');
        $token   = (string) $crawler->filter('.at-stage-form input[name="_token"]')->attr('value');
        $url     = '/atelier/candidatures/' . $application->getId() . '/etape';

        $this->client->request('POST', $url, ['_token' => $token, 'stage' => 'accepted', '_back' => '/atelier/candidatures?origine=bazaart']);
        $this->assertResponseRedirects('/atelier/candidatures?origine=bazaart');

        // Un lien de retour vers un autre site est ignoré.
        $this->client->request('POST', $url, ['_token' => $token, 'stage' => 'rejected', '_back' => '//site-pirate.example/atelier']);
        $this->assertResponseRedirects('/atelier/candidatures');

        $this->em->clear();
        $reloaded = $this->em->getRepository(OpportunityApplication::class)->find($application->getId());
        self::assertSame(ApplicationStage::Rejected, $reloaded?->getStage());
        self::assertNotNull($reloaded?->getClosedAt());
    }

    public function testNotesAreSavedAutomaticallyAsJson(): void
    {
        $application = $this->catalogue($this->artist);
        $this->loginAs($this->artist);
        $url = '/atelier/candidatures/' . $application->getId() . '/notes';

        $this->client->request('POST', $url, [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'faux', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ], '{"notes":"x"}');
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('POST', $url, [], [], [
            'CONTENT_TYPE'          => 'application/json',
            'HTTP_X_CSRF_TOKEN'     => $this->ajaxToken(),
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ], (string) json_encode(['notes' => "Pièces à réunir :\r\nportfolio, CV"]));
        $this->assertResponseIsSuccessful();
        $json = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue($json['ok'] ?? false);
        self::assertMatchesRegularExpression('/^\d{2}:\d{2}$/', (string) ($json['savedAt'] ?? ''));

        $this->em->clear();
        self::assertSame("Pièces à réunir :\nportfolio, CV", $this->em->getRepository(OpportunityApplication::class)->find($application->getId())?->getNotes());
    }

    public function testDeleteNeedsItsOwnToken(): void
    {
        $application = $this->external($this->artist, 'Bourse d\'écriture');
        $this->loginAs($this->artist);
        $crawler = $this->client->request('GET', '/atelier/candidatures/' . $application->getId());
        $url     = '/atelier/candidatures/' . $application->getId() . '/supprimer';

        // Le jeton de la fiche ne vaut pas pour la suppression.
        $sheetToken = (string) $crawler->filter('form[action$="/modifier"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $url, ['_token' => $sheetToken]);
        self::assertNotNull($this->findApplication($this->artist));

        $deleteToken = (string) $crawler->filter('form[action$="/supprimer"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $url, ['_token' => $deleteToken]);
        $this->assertResponseRedirects('/atelier/candidatures');
        self::assertNull($this->findApplication($this->artist));
    }

    // ═════════════════════════════════════════════════════════════════════
    // Outils
    // ═════════════════════════════════════════════════════════════════════

    private function catalogue(User $user): OpportunityApplication
    {
        $application = (new OpportunityApplication($user))->setResource($this->resource);
        $this->em->persist($application);
        $this->em->flush();

        return $application;
    }

    private function external(User $user, string $title, ?\DateTimeImmutable $deadline = null): OpportunityApplication
    {
        $application = (new OpportunityApplication($user))
            ->setExternalTitle($title)
            ->setPersonalDeadline($deadline);
        $this->em->persist($application);
        $this->em->flush();

        return $application;
    }

    private function findApplication(User $user): ?OpportunityApplication
    {
        $this->em->clear();

        return $this->em->getRepository(OpportunityApplication::class)->findOneBy(['user' => $user->getId()]);
    }

    /**
     * Clique sur le cœur de la fiche ressource (requête AJAX, comme le JS de la page).
     *
     * @param array<string, string> $extra
     *
     * @return array<string, mixed>
     */
    private function toggleHeart(array $extra = []): array
    {
        $crawler = $this->client->request('GET', '/resources/' . $this->resource->getId());
        $token   = (string) $crawler->filter('form.favorite-form input[name="_token"]')->attr('value');

        $this->client->request('POST', '/resources/' . $this->resource->getId() . '/favorite', ['_token' => $token] + $extra, [], [
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);
        $this->assertResponseIsSuccessful();

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** Jeton CSRF des appels fetch(), lu dans la balise <meta> du gabarit de l'atelier. */
    private function ajaxToken(): string
    {
        $crawler = $this->client->request('GET', '/atelier/candidatures');

        return (string) $crawler->filter('meta[name="atelier-csrf"]')->attr('content');
    }

    /** @param array<string, mixed> $payload */
    private function postJson(string $url, array $payload, string $token): void
    {
        $this->client->request('POST', $url, [], [], [
            'CONTENT_TYPE'          => 'application/json',
            'HTTP_X_CSRF_TOKEN'     => $token,
            'HTTP_ACCEPT'           => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ], (string) json_encode($payload));
    }
}
