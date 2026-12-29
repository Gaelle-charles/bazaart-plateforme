<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

/**
 * PricingPageTest : la page des tarifs (/tarifs) ne se contredit pas sur l'abonnement
 * annuel, et ne promet pas les lives pendant qu'ils sont en pause.
 *
 * POURQUOI CE TEST (29/12/2026) :
 *   La carte annuelle affichait à la fois « économisez 39,80 € » et « 2 mois offerts
 *   vs mensuel ». Or 12 × 9,90 € - 79 € = 39,80 €, soit 4 mois de mensuel
 *   (4 × 9,90 € = 39,60 €) : « 2 mois offerts » n'aurait été juste qu'avec un annuel
 *   à 99 €. Gaëlle a choisi de garder 79 € et d'annoncer « 4 mois offerts par rapport
 *   au mensuel ».
 *
 * COMMENT IL LE PROUVE :
 *   Le test ne recopie pas les prix. Il LIT les deux prix affichés en grand sur les
 *   cartes (9,90 € et 79 €), refait les calculs, puis vérifie que chaque chiffre de la
 *   page en découle. Si un jour un prix change à un seul endroit (la carte, le tableau
 *   comparatif, le calcul de l'économie dans le template, ou l'équivalent mensuel
 *   passé par SubscriptionController), le test casse et montre la phrase qui ne suit pas.
 *
 * SCÉNARIOS :
 *   1. Le tableau comparatif reprend les prix des cartes
 *   2. L'équivalent mensuel et l'économie de l'annuel découlent des deux prix
 *      (au tu, comme le reste de la page, et avec une virgule décimale)
 *   3. Les « mois offerts » de l'annuel correspondent à l'économie (4 aujourd'hui) :
 *      plus de « 2 mois offerts »
 *   4. Les lives n'apparaissent que s'ils sont ouverts (app.lives_enabled) : sur les
 *      deux cartes, dans le tableau comparatif et dans la note sous le tableau
 *
 * La page est publique : on la visite sans se connecter, aucune donnée à créer en base.
 */
final class PricingPageTest extends AbstractE2ETestCase
{
    // ─── Scénarios ────────────────────────────────────────────────────────────

    public function testTarifs_LeTableauComparatifReprendLesPrixDesCartes(): void
    {
        $crawler = $this->openPricingPage();
        [$monthly, $annual] = $this->cardPrices($crawler);

        // L'en-tête de colonne « Mensuel » n'a pas de classe à lui : on le retrouve par
        // son texte. reduce() garde les seuls éléments pour lesquels la fonction répond true.
        $monthlyHeader = $crawler->filter('.pr-compare thead th')
            ->reduce(static fn (Crawler $th): bool => str_starts_with(trim($th->text()), 'Mensuel'));
        $this->assertCount(1, $monthlyHeader, 'Une seule colonne « Mensuel » attendue dans le tableau comparatif.');

        $this->assertSame(
            $monthly,
            $this->euroCents($this->normalize($monthlyHeader->text())),
            'Le tableau comparatif doit afficher le même prix mensuel que la carte.'
        );
        $this->assertSame(
            $annual,
            $this->euroCents($this->textOf($crawler, '.pr-compare thead th.pr-compare__col-annual')),
            'Le tableau comparatif doit afficher le même prix annuel que la carte.'
        );
    }

    public function testTarifs_LEquivalentMensuelEtLEconomieDecoulentDesDeuxPrix(): void
    {
        $crawler = $this->openPricingPage();
        [$monthly, $annual] = $this->cardPrices($crawler);
        $equivalent = $this->textOf($crawler, '.pr-card--annual .pr-price__equiv');

        // Équivalent mensuel : 79 € / 12 = 6,583... → 6,58 €, arrondi au centime comme
        // l'indique SubscriptionController (annualMonthlyEquivalent).
        $this->assertStringContainsString(
            sprintf('soit %s €/mois', $this->euros((int) round($annual / 12))),
            $equivalent,
            'L\'équivalent mensuel doit être le prix annuel divisé par 12, écrit avec une virgule.'
        );

        // Économie : 12 × 9,90 € - 79 € = 39,80 €. « économise » au tu : la page tutoie
        // les artistes partout ailleurs (« Choisis ton abonnement », « Abonne-toi »).
        $this->assertStringContainsString(
            sprintf('économise %s €', $this->euros(12 * $monthly - $annual)),
            $equivalent,
            'L\'économie annoncée doit être 12 mois de mensuel moins le prix annuel.'
        );
    }

    public function testTarifs_LesMoisOffertsDeLAnnuelCorrespondentALEconomie(): void
    {
        $crawler = $this->openPricingPage();
        [$monthly, $annual] = $this->cardPrices($crawler);

        // Combien de mois de mensuel l'économie paie en entier : 3 980 / 990 = 4,02 → 4.
        // intdiv() arrondit vers le bas : annoncer un mois de plus que l'économie réelle
        // serait une promesse que Bazaart ne tient pas.
        $freeMonths = intdiv(12 * $monthly - $annual, $monthly);

        $features = $this->textOf($crawler, '.pr-card--annual .pr-features');
        $this->assertStringContainsString(
            sprintf('%d mois offerts par rapport au mensuel', $freeMonths),
            $features,
            'La carte annuelle doit annoncer autant de mois offerts que l\'économie en paie.'
        );

        // Aucun AUTRE nombre de « mois offerts » sur la carte annuelle : c'est ainsi
        // que « 2 mois offerts » (le texte d'avant le 29/12/2026) est repéré.
        preg_match_all('/(\d+) mois offerts/u', $features, $matches);
        $this->assertSame(
            [(string) $freeMonths],
            array_values(array_unique($matches[1])),
            'La carte annuelle ne doit annoncer qu\'un seul nombre de mois offerts.'
        );
    }

    /**
     * Les deux états de l'interrupteur sont vérifiés, quel que soit celui du site le jour
     * du test : relancer les lives ne doit pas casser ce test, et doit suffire à les
     * faire revenir sur la page.
     *
     * @param int $features nombre d'avantages listés sur la carte mensuelle
     */
    #[DataProvider('livesSwitchProvider')]
    public function testTarifs_NePrometLesLivesQueSIlsSontOuverts(bool $livesEnabled, int $features, string $note): void
    {
        // Même variable que celle de config/packages/twig.yaml. Elle vaut pour la première
        // requête du test : le noyau n'est redémarré qu'à la suivante.
        static::getContainer()->get('twig')->addGlobal('lives_enabled', $livesEnabled);

        $crawler = $this->openPricingPage();

        // Contenu de la page seulement : le menu et le pied de page ont leur propre condition.
        $this->assertSame(
            $livesEnabled,
            1 === preg_match('/\blives?\b/iu', $this->textOf($crawler, 'main#main-content')),
            'La page Tarifs doit parler des lives seulement s\'ils sont ouverts.'
        );

        $monthly = $crawler->filter('.pr-card--monthly .pr-features li');
        $annual  = $crawler->filter('.pr-card--annual .pr-features li');
        $this->assertCount($features, $monthly);
        $this->assertCount($features + 1, $annual, 'Même liste que le mensuel, plus les mois offerts.');

        $rows = $crawler->filter('.pr-compare tbody th')->each(static fn (Crawler $th): string => $th->text());
        $this->assertSame($livesEnabled, in_array('Lives', $rows, true));

        $this->assertStringContainsString($note, $this->textOf($crawler, '.pr-compare__note'));
    }

    /**
     * @return iterable<string, array{0: bool, 1: int, 2: string}>
     */
    public static function livesSwitchProvider(): iterable
    {
        yield 'lives en pause' => [false, 3, '(consultation réduite des opportunités, sans alertes ni messagerie). Abonne-toi'];
        yield 'lives ouverts'  => [true, 4, '(consultation réduite des opportunités, sans alertes, messagerie ni lives). Abonne-toi'];
    }

    // ─── Outils de lecture de la page ─────────────────────────────────────────

    /**
     * Ouvre /tarifs en visiteur (non connecté) et vérifie que la page répond 200.
     */
    private function openPricingPage(): Crawler
    {
        $crawler = $this->client->request('GET', '/tarifs');
        $this->assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * Les deux prix affichés en grand sur les cartes, en centimes : [mensuel, annuel].
     *
     * @return array{0: int, 1: int}
     */
    private function cardPrices(Crawler $crawler): array
    {
        $monthly = $this->euroCents($this->textOf($crawler, '.pr-card--monthly .pr-price__amount'));
        $annual  = $this->euroCents($this->textOf($crawler, '.pr-card--annual .pr-price__amount'));

        // Garde-fou : un prix lu à 0 rendrait les calculs absurdes (division par zéro).
        $this->assertGreaterThan(0, $monthly, 'Prix mensuel introuvable sur la carte.');
        $this->assertGreaterThan(0, $annual, 'Prix annuel introuvable sur la carte.');

        return [$monthly, $annual];
    }

    /**
     * Texte de l'unique élément visé par le sélecteur CSS, espaces normalisés.
     */
    private function textOf(Crawler $crawler, string $selector): string
    {
        $node = $crawler->filter($selector);
        $this->assertCount(1, $node, sprintf('Un seul élément « %s » attendu sur /tarifs.', $selector));

        return $this->normalize($node->text());
    }

    /**
     * Remplace les espaces insécables par des espaces simples et resserre les blancs.
     *
     * POURQUOI : le template écrit « 79&nbsp;&euro;/an ». À l'écran on voit une espace,
     * mais la chaîne PHP contient le caractère U+00A0 (ou U+202F, l'espace fine). On les
     * ramène à une espace ordinaire pour comparer les phrases sans ce détail typographique.
     */
    private function normalize(string $text): string
    {
        $text = str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * Premier montant en euros trouvé dans un texte, converti en centimes.
     *
     * « 9,90 € » → 990 ; « Annuel 79 €/an » → 7900.
     * POURQUOI DES CENTIMES : en nombres à virgule (float), 9.9 * 12 vaut
     * 118.80000000000001 ; en entiers, les calculs tombent juste.
     */
    private function euroCents(string $text): int
    {
        $found = preg_match('/(\d+)(?:,(\d{2}))?\s*€/u', $text, $matches);
        $this->assertSame(1, $found, sprintf('Aucun montant en euros dans « %s ».', $text));

        return (int) $matches[1] * 100 + (int) ($matches[2] ?? 0);
    }

    /**
     * Centimes → montant écrit comme sur le site : 3980 → « 39,80 ».
     */
    private function euros(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ');
    }
}
