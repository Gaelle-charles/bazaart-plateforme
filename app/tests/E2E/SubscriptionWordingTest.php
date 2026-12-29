<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

/**
 * SubscriptionWordingTest : les pages d'abonnement tutoient les artistes et n'ont
 * aucun tiret long dans leurs libellés.
 *
 * POURQUOI CE TEST (29/12/2026) :
 *   Deux règles d'écriture du dépôt (CLAUDE.md) n'étaient pas suivies sur ces pages :
 *     - les textes affichés aux artistes sont au « tu » ;
 *     - aucun tiret long (« — », &#8212;) ni demi-cadratin (« – », &#8211;) dans un
 *       libellé.
 *   La page « Mon abonnement » affichait « Mensuel — 9,90 €/mois ».
 *
 * CE QUE LE TEST VÉRIFIE :
 *   1. « Mon abonnement » écrit le plan avec deux-points : « Mensuel : 9,90 €/mois »,
 *      « Annuel : 79 €/an » (prix inchangés).
 *   2. Les quatre pages d'abonnement (/tarifs, « Mon abonnement », paiement réussi,
 *      paiement annulé) ne vouvoient pas et n'ont aucun tiret long.
 *
 * Seul le contenu de la page est lu (<main id="main-content"> de base_app.html.twig :
 * messages flash compris), pas le menu ni le pied de page, communs à tout le site.
 */
final class SubscriptionWordingTest extends AbstractE2ETestCase
{
    /**
     * Mots courants en « -ez » qui ne sont pas des verbes au vouvoiement : ils ne
     * comptent pas comme vouvoiement (voir assertWritingRules()).
     */
    private const array EZ_WORDS = ['chez', 'assez', 'nez', 'rez'];

    protected function setUp(): void
    {
        parent::setUp();

        // Base propre : chaque test crée un compte (users.email est UNIQUE) et,
        // parfois, un abonnement.
        $this->purgeDatabase();
    }

    // ─── 1. Libellé du plan sur « Mon abonnement » ───────────────────────────

    /**
     * Chaque plan et le libellé attendu (espaces insécables ramenées à des espaces
     * simples par normalize()).
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function plans(): iterable
    {
        yield 'plan mensuel' => ['monthly', 'Mensuel : 9,90 €/mois'];
        yield 'plan annuel'  => ['annual', 'Annuel : 79 €/an'];
    }

    #[DataProvider('plans')]
    public function testMonAbonnement_LibelleDuPlan_DeuxPointsSansTiretLong(string $plan, string $expected): void
    {
        $artist = $this->createArtistUser();
        // createActiveSubscription() crée un plan mensuel : on choisit ici le plan testé.
        $this->createActiveSubscription($artist)->setPlan($plan);
        $this->em->flush();
        $this->loginAs($artist);

        $crawler = $this->client->request('GET', '/subscription/manage');
        $this->assertResponseIsSuccessful();

        // La ligne « Plan » de la fiche : on la retrouve par son étiquette.
        // reduce() garde les seules lignes pour lesquelles la fonction répond true.
        $planRow = $crawler->filter('.sm-row')
            ->reduce(static fn (Crawler $row): bool => trim($row->filter('.sm-row__label')->text()) === 'Plan');
        $this->assertCount(1, $planRow, 'Une seule ligne « Plan » attendue sur « Mon abonnement ».');

        $this->assertSame(
            $expected,
            $this->normalize($planRow->filter('.sm-row__value')->text()),
            'Le plan s\'écrit « Plan : prix », avec deux-points et les prix inchangés.'
        );
    }

    // ─── 2. Aucune page d'abonnement ne vouvoie ni n'a de tiret long ─────────

    /**
     * Les quatre pages d'abonnement, et si l'artiste doit être abonné·e pour la voir
     * (« Mon abonnement » renvoie vers /tarifs sans abonnement actif).
     *
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function subscriptionPages(): iterable
    {
        yield 'tarifs'          => ['/tarifs', false];
        yield 'mon abonnement'  => ['/subscription/manage', true];
        yield 'paiement réussi' => ['/subscription/success', false];
        yield 'paiement annulé' => ['/subscription/cancel', false];
    }

    #[DataProvider('subscriptionPages')]
    public function testPagesDAbonnement_AuTuSansTiretLong(string $url, bool $subscribed): void
    {
        $artist = $this->createArtistUser();
        if ($subscribed) {
            $this->createActiveSubscription($artist);
        }
        $this->loginAs($artist);

        $this->client->request('GET', $url);
        $this->assertResponseIsSuccessful();

        $this->assertWritingRules($this->pageText(), $url);
    }

    // ─── Outils ───────────────────────────────────────────────────────────────

    /**
     * Vérifie les règles d'écriture du dépôt sur un texte affiché à un·e artiste.
     *
     * Tutoiement : on cherche les mots qui n'existent qu'au vouvoiement (« vous »,
     * « votre », « vos », « veuillez ») et les verbes en « -ez » (« Découvrez »,
     * « Gérez », « réessayez »). Quelques mots courants finissent aussi par « -ez »
     * sans être des verbes : ils sont écartés (EZ_WORDS).
     */
    private function assertWritingRules(string $text, string $where): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/[\x{2014}\x{2013}]/u',
            $text,
            sprintf('Tiret long ou demi-cadratin sur %s : « %s »', $where, $text)
        );

        // /u : la chaîne est lue en UTF-8, et \b, \p{L} reconnaissent les lettres
        // accentuées (« Découvrez » est un seul mot).
        preg_match_all('/\b(?:vous|votre|vos|veuillez|\p{L}+ez)\b/iu', $text, $matches);
        $vouvoiement = array_values(array_filter(
            $matches[0],
            static fn (string $word): bool => !in_array(mb_strtolower($word), self::EZ_WORDS, true),
        ));

        $this->assertSame(
            [],
            $vouvoiement,
            sprintf('Vouvoiement sur %s : « %s »', $where, $text)
        );
    }

    /**
     * Texte du contenu de la dernière page affichée : messages flash et bloc content
     * (<main id="main-content">), espaces normalisés.
     */
    private function pageText(): string
    {
        $main = $this->client->getCrawler()->filter('#main-content');
        $this->assertCount(1, $main, 'La page doit avoir un <main id="main-content">.');

        return $this->normalize($main->text());
    }

    /**
     * Remplace les espaces insécables par des espaces simples et resserre les blancs.
     *
     * POURQUOI : le template écrit « Mensuel&nbsp;: ». À l'écran on voit une espace,
     * mais la chaîne PHP contient le caractère U+00A0 (ou U+202F, l'espace fine). On
     * les ramène à une espace ordinaire pour comparer les phrases sans ce détail.
     * Même outil que PricingPageTest::normalize().
     */
    private function normalize(string $text): string
    {
        $text = str_replace(["\u{00A0}", "\u{202F}"], ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
