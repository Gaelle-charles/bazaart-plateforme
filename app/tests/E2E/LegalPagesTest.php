<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DomCrawler\Crawler;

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
 *   5. Google Analytics, chargé après « Accepter », est annoncé partout où le site
 *      parle de cookies : politique, bandeau et mentions légales
 *   6. La politique ne cite que des prestataires qui servent vraiment (ni Sentry,
 *      ni Bunny.net)
 *   7. On peut changer d'avis : « Gérer les cookies » en pied de page et dans la
 *      politique, et refuser arrête la mesure
 *   8. Les CGU ne citent les lives parmi les services que s'ils sont ouverts
 *      (app.lives_enabled)
 *
 * Le clic sur « Accepter » ou « Refuser » est du JavaScript, que PHPUnit n'exécute
 * pas : les tests 5 et 7 vérifient le HTML servi et le branchement des boutons.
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

    /**
     * Les deux états de l'interrupteur sont vérifiés, quel que soit celui du site le jour
     * du test (même méthode que PricingPageTest).
     */
    #[TestWith([false], 'lives en pause')]
    #[TestWith([true], 'lives ouverts')]
    public function testCgu_NeCitentLesLivesQueSIlsSontOuverts(bool $livesEnabled): void
    {
        // Même variable que celle de config/packages/twig.yaml. Elle vaut pour la première
        // requête du test : le noyau n'est redémarré qu'à la suivante.
        static::getContainer()->get('twig')->addGlobal('lives_enabled', $livesEnabled);

        $crawler = $this->client->request('GET', '/cgu');
        $this->assertResponseIsSuccessful();

        $services = $crawler->filter('section[aria-labelledby="cgu-1"] .legal-list li')
            ->each(static fn (Crawler $li): string => $li->text());
        $this->assertCount($livesEnabled ? 5 : 4, $services);
        $this->assertSame($livesEnabled, in_array('Lives : webinaires et événements en direct', $services, true));

        // Nulle part ailleurs dans le texte des CGU : le menu et le pied de page, hors de
        // .legal-page, ont leur propre condition.
        $this->assertSame($livesEnabled, 1 === preg_match('/\blives?\b/iu', $crawler->filter('.legal-page')->text()));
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

    public function testMesureDAudience_AnnonceeCommeLeSiteLaFait(): void
    {
        $crawler = $this->client->request('GET', '/confidentialite');
        $this->assertResponseIsSuccessful();

        // L'identifiant de mesure est lu dans la page elle-même (base.html.twig) : si la
        // propriété Google Analytics change, le nom du cookie écrit ici doit suivre.
        $this->assertSame(1, preg_match("/var GA_ID = 'G-([A-Z0-9]+)'/", (string) $this->client->getResponse()->getContent(), $match));
        $cookies = $crawler->filter('section[aria-labelledby="section-cookies"]')->text();
        $this->assertStringContainsString('_ga et _ga_' . $match[1], $cookies);
        $this->assertStringContainsString('seulement si vous cliquez sur « Accepter »', $cookies);
        $this->assertStringNotContainsString('Nous n\'utilisons pas Google', $crawler->filter('.legal-page')->text());

        // Consentement, et non plus « intérêt légitime » pour des statistiques « anonymes ».
        $purpose = $crawler->filter('section[aria-labelledby="section-finalites"] tr')
            ->reduce(static fn ($row): bool => str_contains($row->text(), 'Google Analytics'));
        $this->assertCount(1, $purpose);
        $this->assertStringContainsString('Consentement (art. 6.1.a)', $purpose->text());
        $this->assertStringNotContainsString('Statistiques d\'usage anonymes', $crawler->filter('.legal-page')->text());

        // Le bandeau dit ce que « Accepter » autorise, sur toutes les pages.
        $banner = $crawler->filter('#cookie-banner-desc')->text();
        $this->assertStringContainsString('autorise aussi la mesure d\'audience avec Google Analytics', $banner);
        $this->assertStringContainsString('Ce choix peut être changé à tout moment', $banner);

        $legalNotice = $this->client->request('GET', '/mentions-legales');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Google Analytics', $legalNotice->filter('section[aria-labelledby="ml-cookies"]')->text());
    }

    public function testPolitiqueDeConfidentialite_SeulementLesPrestatairesQuiServent(): void
    {
        $crawler = $this->client->request('GET', '/confidentialite');
        $this->assertResponseIsSuccessful();

        $providers = $crawler->filter('section[aria-labelledby="section-sous-traitants"]')->text();
        foreach (['DigitalOcean', 'Brevo', 'Stripe', 'Google Ireland Limited'] as $used) {
            $this->assertStringContainsString($used, $providers);
        }

        $page = $crawler->filter('.legal-page')->text();
        $this->assertStringNotContainsStringIgnoringCase('sentry', $page, 'Sentry n\'est pas installé.');
        $this->assertStringNotContainsStringIgnoringCase('bunny', $page, 'Le lecteur Bunny n\'est pas intégré.');
    }

    public function testChoixDesCookies_ModifiableAToutMoment(): void
    {
        $crawler = $this->client->request('GET', '/confidentialite');
        $this->assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();

        // Un bouton dans la page, un autre dans le pied de page commun à tout le site public.
        foreach (['.legal-page', 'footer'] as $place) {
            $button = $crawler->filter($place . ' button[onclick="cookieConsentReopen()"]');
            $this->assertCount(1, $button, $place);
            $this->assertSame('Gérer les cookies', $button->text());
        }
        $this->client->request('GET', '/');
        $this->assertSelectorTextSame('footer button[onclick="cookieConsentReopen()"]', 'Gérer les cookies');

        // Les fonctions appelées par ces boutons et par « Refuser » existent bien.
        $this->assertStringContainsString('window.cookieConsentReopen = function', $html);
        $this->assertStringContainsString('window._bzrtStopGA = stopGA', $html);
        $this->assertStringContainsString('cookieConsent(\'refused\')', $crawler->filter('#cookie-refuse')->attr('onclick') ?? '');

        // L'accord donné avec l'ancien bandeau, qui ne parlait pas de mesure d'audience,
        // ne charge plus Google Analytics : la valeur enregistrée a changé.
        $this->assertStringContainsString('cookieConsent(\'audience\')', $crawler->filter('#cookie-accept')->attr('onclick') ?? '');
        $this->assertStringNotContainsString("=== 'accepted'", $html);
    }
}
