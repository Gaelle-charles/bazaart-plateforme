<?php

declare(strict_types=1);

namespace App\Tests\E2E;

/**
 * LegalPagesTest — les pages légales s'affichent et décrivent la suppression de
 * compte telle qu'elle se fait (ADR-0041, décision du 21/12/2026).
 *
 * Un lien vers une route inexistante ferait planter la page (erreur 500) sans
 * que la vérification de syntaxe Twig ne le voie : ce test le repère.
 *
 * SCÉNARIOS :
 *   1. Politique de confidentialité : effacement des données, contenus sous
 *      « Compte supprimé », historique des paiements gardé
 *   2. CGU : la suppression du compte arrête l'abonnement
 */
final class LegalPagesTest extends AbstractE2ETestCase
{
    public function testPolitiqueDeConfidentialite_DecritLEffacement(): void
    {
        $this->client->request('GET', '/confidentialite');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#section-conservation + ul', 'vos données personnelles sont effacées immédiatement');
        $this->assertSelectorTextContains('#section-conservation + ul', 'Compte supprimé');
        $this->assertSelectorTextContains('#section-conservation + ul', 'Historique des paiements');
    }

    public function testCgu_LaSuppressionArreteLAbonnement(): void
    {
        $this->client->request('GET', '/cgu');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#cgu-8 ~ p', 'Vos données personnelles');
        $this->assertAnySelectorTextContains('#cgu-8 ~ p', 'la suppression du compte l\'arrête immédiatement');
    }
}
