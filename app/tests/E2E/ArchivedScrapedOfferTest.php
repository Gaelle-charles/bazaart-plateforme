<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\DTO\ScrapedOpportunity;
use App\Entity\ScrapedResource;
use App\Entity\ScrapingSource;
use App\Enum\ScrapedResourceStatus;
use App\Enum\ScrapingSourceType;
use App\Repository\ScrapedResourceRepository;
use App\Service\PersistResult;
use App\Service\ScrapedResourcePersister;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * ArchivedScrapedOfferTest : une offre archivée le reste, même si sa source l'affiche
 * encore.
 *
 * Avant le 01/01/2027, chaque collecte ramenait dans « À vérifier » les offres archivées
 * encore en ligne : celles dont la date était passée, pour 48 h, et celles que l'équipe
 * avait archivées à la main. Décision de Gaëlle : elles restent archivées, sauf si leur
 * source annonce une nouvelle date limite.
 *
 * Ce que l'on vérifie, avec l'heure réelle et des dates calculées :
 *   1. la collecte laisse l'offre telle quelle, et n'efface pas la date connue ;
 *   2. une nouvelle date limite à venir la ramène ;
 *   3. « Remettre à vérifier » la ramène aussi, si elle a été archivée par erreur ;
 *   4. « Dernier scraping » donne la dernière collecte, même si elle n'a rien ramené.
 */
class ArchivedScrapedOfferTest extends AbstractE2ETestCase
{
    private const URL   = 'https://exemple.test/residence';
    private const TITLE = 'Résidence au Gosier';

    private ScrapedResourceRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        $this->repository = static::getContainer()->get(ScrapedResourceRepository::class);
    }

    // ═════════════════════════════════════════════════════════════════════
    // La collecte retrouve l'offre
    // ═════════════════════════════════════════════════════════════════════

    /**
     * @param string $known     Date limite connue au moment de l'archivage (« +20 days »), ou vide
     * @param string $announced Date limite lue par la collecte suivante
     */
    #[TestWith(['-20 days', '-20 days'], 'close, même date')]
    #[TestWith(['-20 days', ''], 'close, date non trouvée cette fois')]
    #[TestWith(['-20 days', 'Avant la fin du mois'], 'close, date illisible cette fois')]
    #[TestWith(['-20 days', '-5 days'], 'prolongée, mais close aussi')]
    #[TestWith(['+20 days', '+20 days'], 'archivée à la main, même date')]
    #[TestWith(['+20 days', '+5 days'], 'archivée à la main, date plus proche')]
    #[TestWith(['', ''], 'archivée à la main, sans date')]
    public function testWithoutANewDeadlineItStaysArchivedAndUntouched(string $known, string $announced): void
    {
        $before = $this->archivedOffer($known);

        $result = $this->collect($announced, 'Un titre reformulé');

        self::assertSame([0, 1], [$result->reactivated, $result->skipped]);
        $offer = $this->offer();
        self::assertSame(ScrapedResourceStatus::Archived, $offer->getStatus());
        self::assertSame(self::TITLE, $offer->getTitle());
        self::assertSame($before->getDeadline(), $offer->getDeadline());
        self::assertEquals($before->getDeadlineDate(), $offer->getDeadlineDate());
    }

    #[TestWith(['-20 days', '+60 days'], 'close, puis nouvelle édition')]
    #[TestWith(['+20 days', '+30 days'], 'archivée à la main, puis prolongée')]
    #[TestWith(['', '+30 days'], 'sans date, puis une date est annoncée')]
    public function testANewDeadlineBringsItBack(string $known, string $announced): void
    {
        $this->archivedOffer($known);

        $result = $this->collect($announced, 'Résidence, nouvelle édition');

        self::assertSame([1, 0], [$result->reactivated, $result->skipped]);
        $offer = $this->offer();
        self::assertSame(ScrapedResourceStatus::Pending, $offer->getStatus());
        self::assertSame('Résidence, nouvelle édition', $offer->getTitle());
        self::assertSame(self::day($announced, 'Y-m-d'), $offer->getDeadlineDate()?->format('Y-m-d'));
        self::assertGreaterThan(new \DateTime('-1 hour'), $offer->getScrapedAt(), 'L\'équipe a 48 h pour la voir');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Les boutons « Archive » et « Remettre à vérifier »
    // ═════════════════════════════════════════════════════════════════════

    public function testTheArchiveButtonIsNotUndoneByTheNextCollection(): void
    {
        $this->collect('+20 days');
        $this->loginAs($this->createAdminUser());

        $this->click('#tab-pending .adm-btn-archive');
        self::assertSelectorTextContains('#tab-archived', self::TITLE);

        $this->collect('+20 days');

        $this->client->request('GET', '/admin/scraped-opportunities');
        self::assertSelectorTextNotContains('#tab-pending', self::TITLE);
        self::assertSelectorTextContains('#tab-archived', self::TITLE);
    }

    #[TestWith(['-20 days', true], 'date passée')]
    #[TestWith(['+20 days', false], 'date à venir')]
    #[TestWith(['', false], 'sans date')]
    public function testTheButtonPutsItBackToReview(string $deadline, bool $expectsWarning): void
    {
        $this->archivedOffer($deadline);
        $this->loginAs($this->createAdminUser());

        $this->click('#tab-archived .adm-btn-reactivate');

        self::assertSelectorTextContains('#tab-pending', self::TITLE);
        self::assertSelectorNotExists('#tab-archived .adm-btn-reactivate');
        $message = $this->client->getCrawler()->filter('.flash--success')->text();
        self::assertStringContainsString('est de nouveau dans "À vérifier"', $message);
        self::assertSame($expectsWarning, str_contains($message, 'Sa deadline est passée'));

        // L'archivage automatique ne la reprend pas tout de suite : l'équipe a 48 h.
        self::assertSame(0, $this->repository->archiveExpired());
        $this->offer()->setScrapedAt(new \DateTime('-3 days'));
        $this->em->flush();
        self::assertSame($expectsWarning ? 1 : 0, $this->repository->archiveExpired());
    }

    public function testTheButtonNeedsAValidTokenAndAnArchivedOffer(): void
    {
        $url = sprintf('/admin/scraped-opportunities/%d/reactivate', $this->archivedOffer('-20 days')->getId());
        $this->loginAs($this->createAdminUser());

        $this->client->request('POST', $url, ['_token' => 'jeton-invalide']);
        self::assertResponseRedirects('/admin/scraped-opportunities');
        self::assertSame(ScrapedResourceStatus::Archived, $this->offer()->getStatus());

        // Publiée entre-temps par un autre admin : la remettre à vérifier permettrait de
        // la publier une seconde fois.
        $form = $this->client->request('GET', '/admin/scraped-opportunities')
            ->filter('#tab-archived .adm-btn-reactivate')->form();
        $this->offer()->setStatus(ScrapedResourceStatus::Verified);
        $this->em->flush();

        $this->client->submit($form);
        self::assertSame(ScrapedResourceStatus::Verified, $this->offer()->getStatus());
    }

    // ═════════════════════════════════════════════════════════════════════
    // « Dernier scraping »
    // ═════════════════════════════════════════════════════════════════════

    public function testLastCollectionDateComesFromTheSourcesNotFromTheOffers(): void
    {
        $this->archivedOffer('-20 days');
        $this->loginAs($this->createAdminUser());

        $this->client->request('GET', '/admin/scraped-opportunities');
        self::assertSelectorTextContains('.adm-scraping-info', 'jamais lancé');

        $this->source('https://exemple.test/a', '2026-12-28 06:00');
        $this->source('https://exemple.test/b', '2026-12-30 07:05');
        $this->source('https://exemple.test/jamais-lue', null);

        $this->client->request('GET', '/admin/scraped-opportunities');
        self::assertSelectorTextContains('.adm-scraping-info', '30/12/2026 à 07:05');

        $this->client->request('GET', '/admin');
        self::assertSelectorTextContains('body', 'Aucune en attente · 30/12');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Aides
    // ═════════════════════════════════════════════════════════════════════

    /** Ce que fait chaque collecte (sites et flux RSS) quand elle trouve l'offre. */
    private function collect(string $deadline, string $title = self::TITLE): PersistResult
    {
        $result = static::getContainer()->get(ScrapedResourcePersister::class)->persistBatch([
            new ScrapedOpportunity(
                title:       $title,
                type:        'Résidence',
                url:         self::URL,
                source:      'exemple.test',
                description: 'Une résidence.',
                deadline:    self::day($deadline, 'd/m/Y'),
            ),
        ]);
        $this->em->clear();

        return $result;
    }

    /** L'offre, collectée il y a dix jours et archivée depuis. */
    private function archivedOffer(string $deadline): ScrapedResource
    {
        $this->collect($deadline);
        $this->offer()->setStatus(ScrapedResourceStatus::Archived)->setScrapedAt(new \DateTime('-10 days'));
        $this->em->flush();

        return $this->offer();
    }

    /** L'offre, relue en base. */
    private function offer(): ScrapedResource
    {
        $this->em->clear();
        $offer = $this->repository->findByUrl(self::URL);
        self::assertNotNull($offer);

        return $offer;
    }

    private function source(string $url, ?string $lastSuccessfulFetch): void
    {
        $this->em->persist((new ScrapingSource())
            ->setNom($url)
            ->setUrl($url)
            ->setType(ScrapingSourceType::RSS)
            ->setLastSuccessfulFetch($lastSuccessfulFetch !== null ? new \DateTime($lastSuccessfulFetch) : null));
        $this->em->flush();
    }

    /** Clique sur le premier bouton trouvé, puis suit la redirection vers la liste. */
    private function click(string $button): void
    {
        $crawler = $this->client->request('GET', '/admin/scraped-opportunities');
        $this->client->submit($crawler->filter($button)->form());
        self::assertResponseRedirects('/admin/scraped-opportunities');
        $this->client->followRedirect();
    }

    /** « +20 days » devient la date écrite dans ce format ; un autre texte reste tel quel. */
    private static function day(string $deadline, string $format): string
    {
        return preg_match('/^[+-]\d+ days$/', $deadline) === 1
            ? (new \DateTimeImmutable($deadline))->format($format)
            : $deadline;
    }
}
