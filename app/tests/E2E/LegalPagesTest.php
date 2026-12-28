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
 *   3. Politique de confidentialité : comptes inactifs, coordonnées de versement
 *      et historique des paiements décrits comme le site les traite (ADR-0042)
 *   4. Plus de « Bazaart ne stocke aucune coordonnée bancaire » : l'IBAN des
 *      personnes payées par Bazaart est gardé (CGU et politique)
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
        // Effacements ajoutés par Mon atelier (ADR-0040) et par les demandes de compte
        // structure (ADR-0046), comme dans AccountErasureService.
        $this->assertSelectorTextContains('#section-conservation + ul', 'candidatures de « Mon atelier » avec leurs notes');
        $this->assertSelectorTextContains('#section-conservation + ul', 'demande de compte structure pas encore validée');
    }

    public function testCgu_LaSuppressionArreteLAbonnement(): void
    {
        $this->client->request('GET', '/cgu');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#cgu-8 ~ p', 'Vos données personnelles');
        $this->assertAnySelectorTextContains('#cgu-8 ~ p', 'la suppression du compte l\'arrête immédiatement');
    }

    public function testPolitiqueDeConfidentialite_DureesDeConservationAppliquees(): void
    {
        $crawler = $this->client->request('GET', '/confidentialite');

        $this->assertResponseIsSuccessful();
        $retention = $crawler->filter('#section-conservation + ul')->text();
        $this->assertStringContainsString('après 3 ans sans connexion', $retention);
        $this->assertStringContainsString('Se connecter suffit à garder son compte', $retention);
        $this->assertStringContainsString('Coordonnées de versement et pièce d\'identité', $retention);
        // Fait par la tâche de nuit depuis le 28/12/2026 (ADR-0044).
        $this->assertStringContainsString('supprimées 6 mois après votre dernier versement', $retention);
        $this->assertStringContainsString('à partir de la fin de l\'année du paiement, puis effacés', $retention);
        $this->assertStringNotContainsString('anonymisées', $retention, 'Ancienne règle des comptes inactifs.');

        $collected = $crawler->filter('section[aria-labelledby="section-donnees"]')->text();
        $this->assertStringContainsString('IBAN', $collected);
        $this->assertStringContainsString('dernière connexion', $collected);
    }

    public function testPlusDePhraseDisantQueBazaartNeGardeAucuneCoordonneeBancaire(): void
    {
        $privacy = $this->client->request('GET', '/confidentialite')->filter('main, body')->first()->text();
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('ne stocke aucune coordonnée bancaire', $privacy);
        $this->assertStringContainsString('Bazaart ne le voit pas et ne le garde pas', $privacy);

        $cgu = $this->client->request('GET', '/cgu')->filter('main, body')->first()->text();
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('ne stocke jamais vos coordonnées bancaires', $cgu);
        $this->assertStringContainsString('Bazaart ne le voit pas et ne le garde pas', $cgu);
    }
}
