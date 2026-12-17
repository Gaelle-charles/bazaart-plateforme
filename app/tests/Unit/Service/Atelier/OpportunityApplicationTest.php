<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Atelier;

use App\Entity\OpportunityApplication;
use App\Entity\Resource;
use App\Entity\User;
use App\Enum\ApplicationStage;
use PHPUnit\Framework\TestCase;

/**
 * Règles métier portées par l'entité OpportunityApplication (ADR-0040, lot 1).
 *
 * Ce sont des calculs purs (aucune base de données) : on instancie l'entité
 * directement. Ils alimentent le Kanban, la vue d'ensemble et la tuile du
 * tableau de bord : une erreur ici fausserait toutes les échéances affichées.
 */
class OpportunityApplicationTest extends TestCase
{
    // ─── Étapes : dates de dépôt et de clôture ──────────────────────────────

    public function testChangeStageKeepsTheFirstSubmissionDate(): void
    {
        $application = $this->external();
        $first       = new \DateTimeImmutable('2026-12-01 10:00');

        $application->changeStage(ApplicationStage::Submitted, $first);
        // Retour en préparation puis nouveau dépôt : la PREMIÈRE date reste.
        $application->changeStage(ApplicationStage::InPreparation, new \DateTimeImmutable('2026-12-02'));
        $application->changeStage(ApplicationStage::Submitted, new \DateTimeImmutable('2026-12-03'));

        self::assertSame(ApplicationStage::Submitted, $application->getStage());
        self::assertEquals($first, $application->getSubmittedAt());
    }

    public function testClosedAtFollowsClosedStagesAndIsClearedOnReopen(): void
    {
        $application = $this->external();
        $now         = new \DateTimeImmutable('2026-12-10 09:00');

        $application->changeStage(ApplicationStage::Rejected, $now);
        self::assertEquals($now, $application->getClosedAt());

        // Une erreur de clic se corrige : rouvrir efface la date de clôture.
        $application->changeStage(ApplicationStage::InPreparation, new \DateTimeImmutable('2026-12-11'));
        self::assertNull($application->getClosedAt());
    }

    public function testChangingToTheSameStageChangesNothing(): void
    {
        $application = $this->external();
        $application->changeStage(ApplicationStage::Accepted, new \DateTimeImmutable('2026-12-01'));
        $application->changeStage(ApplicationStage::Accepted, new \DateTimeImmutable('2026-12-20'));

        self::assertEquals(new \DateTimeImmutable('2026-12-01'), $application->getClosedAt());
    }

    // ─── Échéances ──────────────────────────────────────────────────────────

    public function testEffectiveDeadlineIsTheEarliestOfPersonalAndOfficial(): void
    {
        $application = $this->fromCatalogue(new \DateTime('2027-01-31'));
        self::assertEquals(new \DateTimeImmutable('2027-01-31'), $application->getEffectiveDeadline(), 'Sans échéance perso : la date officielle.');

        $application->setPersonalDeadline(new \DateTimeImmutable('2027-01-20'));
        self::assertEquals(new \DateTimeImmutable('2027-01-20'), $application->getEffectiveDeadline(), 'Échéance perso plus tôt : elle compte.');

        $application->setPersonalDeadline(new \DateTimeImmutable('2027-02-15'));
        self::assertEquals(new \DateTimeImmutable('2027-01-31'), $application->getEffectiveDeadline(), 'Échéance perso trop tardive : la date officielle reste la limite.');
    }

    public function testEffectiveDeadlineWithoutAnyDateIsNull(): void
    {
        self::assertNull($this->external()->getEffectiveDeadline());
        self::assertNull($this->external()->daysUntilDeadline(new \DateTimeImmutable('2026-12-17')));
    }

    public function testDaysUntilDeadlineCountsWholeDays(): void
    {
        $today       = new \DateTimeImmutable('2026-12-17 00:00');
        $application = $this->external();

        $application->setPersonalDeadline(new \DateTimeImmutable('2026-12-19'));
        self::assertSame(2, $application->daysUntilDeadline($today));

        $application->setPersonalDeadline(new \DateTimeImmutable('2026-12-17'));
        self::assertSame(0, $application->daysUntilDeadline($today));

        $application->setPersonalDeadline(new \DateTimeImmutable('2026-12-14'));
        self::assertSame(-3, $application->daysUntilDeadline($today), 'Une date passée donne un nombre négatif.');

        // L'heure de $today ne change pas le résultat (on compare des jours).
        $application->setPersonalDeadline(new \DateTimeImmutable('2026-12-18'));
        self::assertSame(1, $application->daysUntilDeadline(new \DateTimeImmutable('2026-12-17 23:59')));
    }

    // ─── Travail de l'artiste (confirmation avant de retirer le cœur) ───────

    public function testFreshApplicationHasNoWork(): void
    {
        $application = $this->fromCatalogue(null);
        self::assertFalse($application->hasWork());

        $application->setNotes("   \n ");
        self::assertFalse($application->hasWork(), 'Des espaces seuls ne sont pas des notes.');
    }

    public function testNotesDeadlineOrStageCountAsWork(): void
    {
        $withNotes = $this->fromCatalogue(null)->setNotes('Relire le règlement');
        self::assertTrue($withNotes->hasWork());

        $withDeadline = $this->fromCatalogue(null)->setPersonalDeadline(new \DateTimeImmutable('2027-01-10'));
        self::assertTrue($withDeadline->hasWork());

        $advanced = $this->fromCatalogue(null);
        $advanced->changeStage(ApplicationStage::InPreparation, new \DateTimeImmutable());
        self::assertTrue($advanced->hasWork());
    }

    // ─── Affichage ──────────────────────────────────────────────────────────

    public function testExternalApplicationUsesItsOwnTitleAndLink(): void
    {
        $application = $this->external()
            ->setExternalOrganization('Région Guadeloupe')
            ->setExternalUrl('https://exemple.fr/appel');

        self::assertTrue($application->isExternal());
        self::assertSame('Résidence d\'écriture', $application->getDisplayTitle());
        self::assertSame('Région Guadeloupe', $application->getDisplayOrganization());
        self::assertSame('https://exemple.fr/appel', $application->getOfficialUrl());
    }

    public function testCatalogueApplicationPrefersTheApplicationPage(): void
    {
        $application = $this->fromCatalogue(null);
        $resource    = $application->getResource();
        self::assertNotNull($resource);
        $resource->setExternalUrl('https://exemple.fr/presentation');
        $resource->setApplicationUrl('https://exemple.fr/deposer');

        self::assertFalse($application->isExternal());
        self::assertSame('Bourse de création', $application->getDisplayTitle());
        self::assertSame('https://exemple.fr/deposer', $application->getOfficialUrl());
    }

    public function testOnlyWebLinksAreShownAsOfficialLink(): void
    {
        // Un lien venu de la collecte automatique ou de l'IA finit dans un <a href> :
        // tout ce qui n'est pas http(s) est écarté.
        $application = $this->fromCatalogue(null);
        $application->getResource()?->setApplicationUrl('javascript:alert(1)');

        self::assertNull($application->getOfficialUrl());
    }

    // ─── Fabriques ──────────────────────────────────────────────────────────

    private function external(): OpportunityApplication
    {
        return (new OpportunityApplication(new User()))->setExternalTitle('Résidence d\'écriture');
    }

    private function fromCatalogue(?\DateTime $officialDeadline): OpportunityApplication
    {
        $resource = (new Resource())->setTitle('Bourse de création')->setDeadline($officialDeadline);

        return (new OpportunityApplication(new User()))->setResource($resource);
    }
}
