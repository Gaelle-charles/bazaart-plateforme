<?php

declare(strict_types=1);

namespace App\Tests\E2E;

/**
 * HomePageTest : les promesses de la page d'accueil correspondent à ce que fait le site.
 *
 * POURQUOI CE TEST (29/12/2026) :
 *   Le bloc d'inscription, en bas de l'accueil, annonçait encore « Gratuit en 2026 »,
 *   alors que l'offre est un mois d'accès complet offert à l'inscription (ADR-0028),
 *   puis un accès gratuit réduit ou un abonnement.
 *
 * SCÉNARIOS :
 *   1. L'étiquette du bloc annonce le premier mois offert, et un compte neuf reçoit
 *      bien un mois : si la durée change dans le code, ce test rappelle le texte
 *   2. L'accueil écrit « Bazaart », jamais « BazaArt »
 *   3. L'accroche dit où se trouve l'association : en Guadeloupe
 *   4. Le pied de page dit que le site est réalisé bénévolement
 */
final class HomePageTest extends AbstractE2ETestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();
    }

    public function testBlocDInscription_AnnonceLePremierMoisOffert(): void
    {
        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('.hm-cta .tile__label', 'Ton premier mois est offert');
        $this->assertSelectorTextContains('.hm-cta', 'Aucune CB requise');
        $this->assertStringNotContainsString('Gratuit en 2026', $crawler->filter('body')->text());

        // Ce que l'étiquette promet : un mois, compté depuis l'inscription.
        $user = $this->createRegularUser('nouvelle@test.fr');
        $this->assertNotNull($user->getCreatedAt());
        $this->assertEquals(
            \DateTimeImmutable::createFromInterface($user->getCreatedAt())->modify('+1 month')->format('Y-m-d H:i'),
            $user->getTrialEndsAt()?->format('Y-m-d H:i'),
            'La durée offerte a changé : mettre à jour l\'étiquette de l\'accueil et la page Tarifs.'
        );
    }

    public function testAccueil_EcritBazaart(): void
    {
        $crawler = $this->client->request('GET', '/');
        $this->assertResponseIsSuccessful();

        // Texte visible, puis descriptions d'images lues par les lecteurs d'écran.
        $this->assertStringNotContainsString('BazaArt', $crawler->filter('body')->text());
        foreach ($crawler->filter('img')->extract(['alt']) as $alt) {
            $this->assertStringNotContainsString('BazaArt', $alt);
        }
        $this->assertStringNotContainsString('BazaArt', $crawler->filter('title')->text());
    }

    public function testAccroche_DitOuSeTrouveLAssociation(): void
    {
        $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.hm-hero', 'Bazaart est une association basée en Guadeloupe.');
    }

    public function testPiedDePage_DitQueLeSiteEstRealiseBenevolement(): void
    {
        $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.kit-footer__legal', 'Site réalisé bénévolement par Gaëlle Code');
    }
}
