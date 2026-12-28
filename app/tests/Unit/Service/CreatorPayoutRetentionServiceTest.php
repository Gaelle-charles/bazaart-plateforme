<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\CreatorPayoutRetentionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CreatorPayoutRetentionServiceTest — jour d'effacement d'un dossier de
 * versement : 6 mois après le dernier versement (ADR-0044).
 *
 * La règle tient au jour près, et un mois plus court ne déborde jamais sur le
 * suivant : déborder repousserait l'effacement au-delà des 6 mois promis.
 */
#[CoversClass(CreatorPayoutRetentionService::class)]
final class CreatorPayoutRetentionServiceTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function versements(): iterable
    {
        yield 'jour ordinaire' => ['2027-01-15', '2027-07-15'];
        yield 'l\'heure du versement ne compte pas' => ['2026-12-28 15:42:10', '2027-06-28'];
        yield 'passage d\'année' => ['2026-10-05', '2027-04-05'];
        yield '31 août, année suivante non bissextile' => ['2026-08-31', '2027-02-28'];
        yield '31 août, année suivante bissextile' => ['2027-08-31', '2028-02-29'];
        yield '29 août, février de 28 jours' => ['2026-08-29', '2027-02-28'];
        yield '31 décembre → 30 juin' => ['2026-12-31', '2027-06-30'];
        yield '31 mars → 30 septembre' => ['2027-03-31', '2027-09-30'];
        yield '29 février → 29 août' => ['2028-02-29', '2028-08-29'];
    }

    #[DataProvider('versements')]
    public function testErasureDay_SixMoisAuJourPres(string $lastPayout, string $expected): void
    {
        $erasureDay = CreatorPayoutRetentionService::erasureDay(new \DateTimeImmutable($lastPayout));

        $this->assertSame($expected . ' 00:00:00', $erasureDay->format('Y-m-d H:i:s'));
    }

    public function testErasureDay_AccepteUneDateModifiableSansLaChanger(): void
    {
        $lastPayout = new \DateTime('2027-01-15 10:00:00');

        CreatorPayoutRetentionService::erasureDay($lastPayout);

        $this->assertSame('2027-01-15 10:00:00', $lastPayout->format('Y-m-d H:i:s'));
    }
}
