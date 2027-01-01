<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\DTO\ScrapedOpportunity;
use App\Entity\Resource;
use App\Entity\ResourceType;
use App\Entity\ScrapedResource;
use App\Enum\ResourceStatus;
use App\Enum\ScrapedResourceStatus;
use App\Repository\ScrapedResourceRepository;
use App\Service\PersistResult;
use App\Service\ScrapedResourcePersister;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * ScrapedOfferClosedLastYearTest : une offre close l'année dernière, encore
 * affichée par sa source, est relue par la collecte cette année.
 *
 * Panne du 01/01/2027 : les dates de l'année précédente n'étaient plus lues. Une
 * offre archivée en décembre revenait dans « Opportunités scrapées » sans date
 * connue, n'était plus jamais archivée, et s'affichait comme une offre sans date
 * limite dans le catalogue si l'équipe cliquait sur « Vérifier ».
 *
 * Ce que l'on vérifie, avec l'heure réelle et des dates calculées (le test vaut
 * donc pour toutes les années) :
 *   1. relue, elle garde sa date et l'archivage automatique la reprend ;
 *   2. « Vérifiée » par erreur, elle reste hors du catalogue ;
 *   3. app:backfill-deadline-date remet les dates effacées pendant la panne.
 *
 * Les limites exactes (quelles années sont lues) sont dans DeadlineParserServiceTest.
 */
class ScrapedOfferClosedLastYearTest extends AbstractE2ETestCase
{
    private const TITLE = 'Résidence close en décembre';
    private const URL   = 'https://exemple.test/residence-decembre';

    private ScrapedResourceRepository $repository;

    /** 15 décembre de l'année dernière, comme l'écrivent beaucoup de sources. */
    private string $deadlineText;
    private string $deadlineDay;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        $this->repository = static::getContainer()->get(ScrapedResourceRepository::class);

        $lastYear           = (int) date('Y') - 1;
        $this->deadlineText = "15/12/$lastYear";
        $this->deadlineDay  = "$lastYear-12-15";
    }

    // ═════════════════════════════════════════════════════════════════════
    // La collecte et l'archivage automatique
    // ═════════════════════════════════════════════════════════════════════

    public function testReadAgainThisYearItKeepsItsDateAndIsArchivedAgain(): void
    {
        $this->collect();
        $this->offer()->setStatus(ScrapedResourceStatus::Archived);
        $this->em->flush();

        // La source l'affiche encore : la collecte la remet « à valider ».
        self::assertSame(1, $this->collect()->reactivated);
        self::assertSame(ScrapedResourceStatus::Pending, $this->offer()->getStatus());
        self::assertSame($this->deadlineDay, $this->offer()->getDeadlineDate()?->format('Y-m-d'));
        self::assertSame(1, $this->repository->countExpired(), 'Elle est dans l\'onglet « Deadline passée »');

        // L'équipe a 48 h pour la voir, puis l'archivage automatique la reprend.
        self::assertSame(0, $this->repository->archiveExpired());
        $this->offer()->setScrapedAt(new \DateTime('-3 days'));
        $this->em->flush();
        self::assertSame(1, $this->repository->archiveExpired());
        self::assertSame(ScrapedResourceStatus::Archived, $this->offer()->getStatus());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Le bouton « Vérifier » et le catalogue
    // ═════════════════════════════════════════════════════════════════════

    public function testVerifiedByMistakeItStaysOutOfTheCatalogue(): void
    {
        $this->collect();

        $type = (new ResourceType())->setName('Résidence artistique');
        $this->em->persist($type);
        $admin = $this->createAdminUser();

        // Une offre encore ouverte, pour être sûr que le catalogue affiche bien des offres.
        $open = (new Resource())
            ->setTitle('Résidence encore ouverte')
            ->setDescription('Une résidence.')
            ->setResourceType($type)
            ->setSubmittedBy($admin)
            ->setStatus(ResourceStatus::Published)
            ->setDeadline(new \DateTime('+1 month'));
        $this->em->persist($open);
        $this->em->flush();

        $this->loginAs($admin);
        $crawler = $this->client->request('GET', '/admin/scraped-opportunities');
        $this->client->submit($crawler->filter('.adm-btn-verify')->form());
        self::assertResponseRedirects('/admin/scraped-opportunities');
        // On suit la redirection : le message de confirmation, qui cite le titre, est
        // affiché ici et non sur la page du catalogue lue plus bas.
        $this->client->followRedirect();

        $published = $this->em->getRepository(Resource::class)->findOneBy(['title' => self::TITLE]);
        self::assertSame(ResourceStatus::Published, $published?->getStatus());
        self::assertSame($this->deadlineDay, $published->getDeadline()?->format('Y-m-d'));

        $this->client->request('GET', '/resources');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Résidence encore ouverte');
        self::assertSelectorTextNotContains('body', self::TITLE);
    }

    // ═════════════════════════════════════════════════════════════════════
    // Le rattrapage des dates effacées
    // ═════════════════════════════════════════════════════════════════════

    public function testBackfillRestoresTheErasedDatesAndNothingElse(): void
    {
        $this->collect();
        $this->collect('https://exemple.test/toute-l-annee', 'Bourse permanente', 'Toute l\'année');
        $this->collect('https://exemple.test/annee-aberrante', 'Date mal lue', '31/05/2000');

        // L'état laissé par la panne : le texte est resté, la date structurée non.
        $this->em->getConnection()->executeStatement('UPDATE scraped_resources SET deadline_date = NULL');

        // Relue à l'identique, l'offre ne se répare pas seule : rien ne change pour
        // Doctrine, donc rien n'est réenregistré. C'est pourquoi il faut la commande.
        $this->collect();
        self::assertNull($this->offer()->getDeadlineDate());

        $this->runBackfill(['--dry-run' => true]);
        self::assertNull($this->offer()->getDeadlineDate(), 'Un essai à blanc n\'écrit rien');

        $this->runBackfill();
        self::assertSame($this->deadlineDay, $this->offer()->getDeadlineDate()?->format('Y-m-d'));
        self::assertNull($this->offer('https://exemple.test/toute-l-annee')->getDeadlineDate());
        self::assertNull($this->offer('https://exemple.test/annee-aberrante')->getDeadlineDate());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Aides
    // ═════════════════════════════════════════════════════════════════════

    /** Ce que fait chaque collecte (sites et flux RSS) pour une offre trouvée. */
    private function collect(string $url = self::URL, string $title = self::TITLE, ?string $deadline = null): PersistResult
    {
        $result = static::getContainer()->get(ScrapedResourcePersister::class)->persistBatch([
            new ScrapedOpportunity(
                title:       $title,
                type:        'Résidence',
                url:         $url,
                source:      'exemple.test',
                description: 'Une résidence.',
                deadline:    $deadline ?? $this->deadlineText,
            ),
        ]);
        $this->em->clear();

        return $result;
    }

    /** L'offre collectée, relue en base. */
    private function offer(string $url = self::URL): ScrapedResource
    {
        $this->em->clear();
        $offer = $this->repository->findByUrl($url);
        self::assertNotNull($offer);

        return $offer;
    }

    /** @param array<string, bool> $options */
    private function runBackfill(array $options = []): void
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:backfill-deadline-date'));

        self::assertSame(Command::SUCCESS, $tester->execute($options));
    }
}
