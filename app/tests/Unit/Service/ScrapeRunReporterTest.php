<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\ScrapeRunReporter;
use PHPUnit\Framework\TestCase;

/**
 * Le carnet de bord du scraping : il doit retenir la cause d'un échec, et
 * l'oublier dès qu'on passe à la source suivante.
 */
final class ScrapeRunReporterTest extends TestCase
{
    public function testKeepsTheFirstReason(): void
    {
        $reporter = new ScrapeRunReporter();
        $reporter->fail('Page introuvable (HTTP 404)');
        $reporter->fail('Réponse de l\'IA vide.', true);

        // La première raison est la cause ; la seconde n'en est qu'une conséquence.
        self::assertSame('Page introuvable (HTTP 404)', $reporter->getReason());
        self::assertFalse($reporter->isGlobal());
    }

    public function testResetForgetsThePreviousSource(): void
    {
        $reporter = new ScrapeRunReporter();
        $reporter->fail('Clé API Mistral absente', true);
        $reporter->reset();

        self::assertNull($reporter->getReason());
        self::assertFalse($reporter->isGlobal());
    }
}
