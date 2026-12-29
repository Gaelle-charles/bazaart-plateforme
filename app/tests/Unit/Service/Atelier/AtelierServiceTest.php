<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Atelier;

use App\Entity\OpportunityApplication;
use App\Entity\Resource;
use App\Entity\User;
use App\Enum\ApplicationStage;
use App\Repository\OpportunityApplicationRepository;
use App\Service\Atelier\AtelierService;
use App\Service\Project\ProjectClock;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * AtelierService (ADR-0040 lot 1) : ajout depuis le catalogue, glisser-déposer,
 * notes, visite guidée.
 *
 * Le repository et l'EntityManager sont simulés (mocks) : on teste les règles
 * de rangement des cartes sans base de données. Les parcours complets, avec la
 * vraie base, sont couverts par tests/E2E/AtelierTest.php.
 */
class AtelierServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject $em;
    private OpportunityApplicationRepository&Stub $repository;
    private AtelierService $service;
    private User $user;

    protected function setUp(): void
    {
        // L'EntityManager est un « mock » (on vérifie les appels à flush/persist),
        // le repository un simple « stub » (il ne fait que renvoyer des cartes).
        $this->em         = $this->createMock(EntityManagerInterface::class);
        $this->repository = $this->createStub(OpportunityApplicationRepository::class);
        // ProjectClock est final et sans dépendance : on utilise le vrai.
        $this->service    = new AtelierService($this->em, $this->repository, new ProjectClock('America/Guadeloupe'));
        // wrapInTransaction() exécute simplement la fonction reçue, comme le vrai
        // EntityManager (sans base de données, il n'y a pas de transaction à ouvrir).
        $this->em->method('wrapInTransaction')->willReturnCallback(fn (callable $func): mixed => $func($this->em));
        $this->user       = new User();
    }

    public function testAddingTheSameOpportunityTwiceCreatesNothing(): void
    {
        $existing = $this->card(1, ApplicationStage::InPreparation, 0);
        $this->repository->method('findOneByUserAndResource')->willReturn($existing);
        $this->em->expects(self::never())->method('persist');
        // Le verrou sur l'artiste est pris AVANT de chercher un doublon : c'est
        // ce qui empêche deux requêtes simultanées de créer deux candidatures.
        $this->em->expects(self::once())->method('lock')->with($this->user, LockMode::PESSIMISTIC_WRITE);

        $result = $this->service->addFromCatalogue($this->user, new Resource());

        self::assertFalse($result['created']);
        self::assertSame($existing, $result['application']);
        self::assertSame(ApplicationStage::InPreparation, $existing->getStage(), 'Un second cœur ne remet pas l\'étape à zéro.');
    }

    public function testNewOpportunityGoesFirstInToStudy(): void
    {
        $older = $this->card(1, ApplicationStage::ToStudy, 0);
        $this->repository->method('findOneByUserAndResource')->willReturn(null);
        $this->repository->method('findInColumn')->willReturn([$older]);
        $this->em->expects(self::once())->method('persist');
        $this->em->expects(self::once())->method('flush');

        $result = $this->service->addFromCatalogue($this->user, new Resource());

        self::assertTrue($result['created']);
        self::assertSame(ApplicationStage::ToStudy, $result['application']->getStage());
        self::assertSame(0, $result['application']->getPosition());
        self::assertSame(1, $older->getPosition(), 'La carte déjà présente descend d\'un cran.');
    }

    public function testMoveOnBoardFollowsTheBrowserOrderButIgnoresForeignCards(): void
    {
        $first  = $this->card(1, ApplicationStage::Submitted, 0);
        $second = $this->card(2, ApplicationStage::Submitted, 1);
        $moved  = $this->card(3, ApplicationStage::InPreparation, 0);
        // La base ne connaît pas encore la carte déplacée dans cette colonne.
        $this->repository->method('findInColumn')->willReturn([$first, $second]);
        $this->em->expects(self::once())->method('flush');

        // 999 n'appartient pas à l'artiste ; la carte 1 manque dans la liste.
        $this->service->moveOnBoard($moved, ApplicationStage::Submitted, [2, 3, 999]);

        self::assertSame(ApplicationStage::Submitted, $moved->getStage());
        self::assertNotNull($moved->getSubmittedAt(), 'Déposer la carte dans « Déposée » note la date de dépôt.');
        self::assertSame(0, $second->getPosition());
        self::assertSame(1, $moved->getPosition());
        self::assertSame(2, $first->getPosition(), 'Une carte absente de la liste est rangée à la suite.');
    }

    public function testBlankNotesAreStoredAsNoNotes(): void
    {
        $application = $this->card(1, ApplicationStage::ToStudy, 0)->setNotes('Ancienne note');
        $this->em->expects(self::once())->method('flush');

        $this->service->saveNotes($application, "  \n ");

        self::assertNull($application->getNotes());
    }

    public function testTourIsMarkedSeenOnlyOnce(): void
    {
        $this->em->expects(self::once())->method('flush');

        $this->service->markTourSeen($this->user);
        $firstSeenAt = $this->user->getAtelierTourSeenAt();
        $this->service->markTourSeen($this->user);

        self::assertNotNull($firstSeenAt);
        self::assertSame($firstSeenAt, $this->user->getAtelierTourSeenAt());
    }

    /** Candidature extérieure avec un identifiant (normalement posé par Doctrine). */
    private function card(int $id, ApplicationStage $stage, int $position): OpportunityApplication
    {
        $application = (new OpportunityApplication($this->user))
            ->setExternalTitle('Appel ' . $id)
            ->setPosition($position);
        if ($stage !== ApplicationStage::ToStudy) {
            $application->changeStage($stage, new \DateTimeImmutable('2026-12-01'));
            if ($stage === ApplicationStage::Submitted) {
                // On repart d'une carte « déjà déposée » sans date pour isoler le test du déplacement.
                (new \ReflectionProperty(OpportunityApplication::class, 'submittedAt'))->setValue($application, null);
            }
        }
        (new \ReflectionProperty(OpportunityApplication::class, 'id'))->setValue($application, $id);

        return $application;
    }
}
