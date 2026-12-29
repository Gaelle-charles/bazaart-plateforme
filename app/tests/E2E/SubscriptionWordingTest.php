<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Tests\Support\FakeStripeHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;

/**
 * SubscriptionWordingTest : les pages d'abonnement tutoient les artistes et n'ont
 * aucun tiret long dans leurs libellés.
 *
 * POURQUOI CE TEST (29/12/2026) :
 *   Des règles d'écriture du dépôt (CLAUDE.md) n'étaient pas suivies sur ces pages :
 *     - les textes affichés aux artistes sont au « tu » ;
 *     - aucun tiret long (« — », &#8212;) ni demi-cadratin (« – », &#8211;) dans un
 *       libellé ;
 *     - « Bazaart », jamais « BazaArt » (la page « Abonnement activé » disait
 *       « Bienvenue dans la communauté BazaArt »).
 *   La page « Mon abonnement » affichait « Mensuel — 9,90 €/mois », et les messages
 *   flash de SubscriptionController vouvoyaient (« Veuillez réessayer », « Vous avez
 *   déjà un abonnement actif »…).
 *
 * CE QUE LE TEST VÉRIFIE :
 *   1. « Mon abonnement » écrit le plan avec deux-points : « Mensuel : 9,90 €/mois »,
 *      « Annuel : 79 €/an » (prix inchangés).
 *   2. Les quatre pages d'abonnement (/tarifs, « Mon abonnement », paiement réussi,
 *      paiement annulé) ne vouvoient pas et n'ont aucun tiret long.
 *   3. Les quatre messages flash du parcours d'abonnement sont au « tu », lus sur la
 *      page où l'artiste les voit après la redirection :
 *        - « Mon abonnement » sans abonnement actif → /tarifs ;
 *        - « S'abonner » déjà abonné·e → « Mon abonnement » ;
 *        - « S'abonner » avec un token de sécurité invalide → /tarifs ;
 *        - « S'abonner » quand Stripe ne répond pas → /tarifs.
 *   4. Les messages du paywall (ADR-0022), qui renvoient vers /tarifs les comptes
 *      sans abonnement ni essai gratuit en cours, sont au « tu » eux aussi :
 *      « Découvre nos offres ci-dessous », comme la page qui les affiche.
 *
 * Stripe n'est jamais appelé pour de vrai : FakeStripeHttpClient remplace le réseau
 * (même outil que AccountDeletionTest).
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

    protected function tearDown(): void
    {
        // Le faux client Stripe est partagé par tout le processus : on rend au SDK
        // son vrai client, pour ne pas le laisser aux tests suivants.
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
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

    // ─── 3. Messages flash du parcours d'abonnement ──────────────────────────

    public function testMonAbonnement_SansAbonnement_MessageAuTuSurLesTarifs(): void
    {
        $this->loginAs($this->createArtistUser());

        $this->client->request('GET', '/subscription/manage');
        $this->assertResponseRedirects('/tarifs');
        $this->client->followRedirect();

        $this->assertFlashOnPage(
            'info',
            'Tu n\'as pas d\'abonnement actif. Découvre nos offres ci-dessous.',
            '/tarifs'
        );
    }

    public function testSabonner_DejaAbonne_MessageAuTuSurMonAbonnement(): void
    {
        $artist = $this->createArtistUser();
        $this->createActiveSubscription($artist);
        $this->loginAs($artist);

        // Le contrôleur voit l'abonnement actif avant d'appeler Stripe : aucune
        // requête Stripe n'est préparée, une requête inattendue ferait échouer le test.
        $this->postSubscribe($this->subscribeToken());
        $this->assertResponseRedirects('/subscription/manage');
        $this->client->followRedirect();

        $this->assertFlashOnPage(
            'info',
            'Tu as déjà un abonnement actif. Gère-le depuis ton espace membre.',
            '/subscription/manage'
        );
    }

    public function testSabonner_TokenInvalide_MessageAuTuSurLesTarifs(): void
    {
        $this->loginAs($this->createArtistUser());

        // Token inventé : isCsrfTokenValid() le refuse (formulaire trafiqué ou
        // session expirée entre l'affichage de /tarifs et le clic).
        $this->postSubscribe('token-invalide');
        $this->assertResponseRedirects('/tarifs');
        $this->client->followRedirect();

        $this->assertFlashOnPage('error', 'Token de sécurité invalide. Réessaie.', '/tarifs');
    }

    public function testSabonner_StripeEnPanne_MessageAuTuSurLesTarifs(): void
    {
        $this->loginAs($this->createArtistUser());
        $token = $this->subscribeToken();

        // Stripe répond par une erreur 500 : le SDK lève une ApiErrorException,
        // que SubscriptionController transforme en message flash.
        $stripe = FakeStripeHttpClient::install()->willRespond(500, ['error' => [
            'type'    => 'api_error',
            'message' => 'Erreur interne de Stripe',
        ]]);

        $this->postSubscribe($token);
        $this->assertResponseRedirects('/tarifs');

        // Le message vient bien de l'appel à Stripe : une seule requête, la création
        // de la session de paiement.
        $this->assertSame([['POST', '/v1/checkout/sessions']], $stripe->requests);

        $this->client->followRedirect();
        $this->assertFlashOnPage(
            'error',
            'Une erreur est survenue lors de la connexion à notre système de paiement. Réessaie dans quelques instants.',
            '/tarifs'
        );
    }

    // ─── 4. Messages du paywall, affichés sur /tarifs ────────────────────────

    /**
     * Chaque page réservée aux abonnés et le message affiché sur /tarifs après le
     * renvoi. « {recipient} » est remplacé par l'id d'un autre membre (lien
     * « Envoyer un message » d'un profil).
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function paywalledPages(): iterable
    {
        yield 'catalogue des ressources' => [
            '/resources',
            'Le catalogue complet des ressources est réservé aux abonnés Bazaart. Découvre nos offres ci-dessous.',
        ];
        yield 'alertes personnalisées' => [
            '/resources/alerts',
            'Les alertes personnalisées sont réservées aux abonnés Bazaart. Découvre nos offres ci-dessous.',
        ];
        yield 'annuaire des artistes' => [
            '/profile/artist/directory',
            'L\'annuaire des artistes est réservé aux abonnés Bazaart. Découvre nos offres ci-dessous.',
        ];
        yield 'messagerie' => [
            '/messages',
            'La messagerie privée est réservée aux abonnés Bazaart. Découvre nos offres ci-dessous.',
        ];
        yield 'nouveau message' => [
            '/messages/new/{recipient}',
            'La messagerie privée est réservée aux abonnés Bazaart. Découvre nos offres ci-dessous.',
        ];
    }

    #[DataProvider('paywalledPages')]
    public function testPaywall_SansAbonnement_MessageAuTuSurLesTarifs(string $url, string $expected): void
    {
        $artist = $this->createArtistUser();
        // Tout nouveau compte a un mois d'essai gratuit (ADR-0028, User::initCreatedAt()),
        // pendant lequel le paywall laisse passer : on le fait finir hier.
        $artist->setTrialEndsAt(new \DateTime('-1 day'));
        $this->em->flush();

        $recipient = $this->createRegularUser('destinataire@test.fr');
        $this->loginAs($artist);

        $this->client->request('GET', str_replace('{recipient}', (string) $recipient->getId(), $url));
        $this->assertResponseRedirects('/tarifs');
        $this->client->followRedirect();

        $this->assertFlashOnPage('info', $expected, '/tarifs (renvoi depuis ' . $url . ')');
    }

    // ─── Outils ───────────────────────────────────────────────────────────────

    /**
     * Le token CSRF du bouton « S'abonner maintenant » (plan mensuel), lu sur /tarifs.
     *
     * POURQUOI LE LIRE DANS LA PAGE : le token est lié à la session du navigateur de
     * test ; il faut donc afficher /tarifs dans ce navigateur, comme le ferait
     * l'artiste. Le champ caché est présent même quand le bouton est désactivé
     * (« Plan actuel »).
     */
    private function subscribeToken(): string
    {
        $this->client->request('GET', '/tarifs');
        $this->assertResponseIsSuccessful();

        $token = $this->getCsrfTokenFromHtml('form[action="/subscribe/monthly"] input[name="_token"]');
        $this->assertNotSame('', $token, 'Token du plan mensuel introuvable sur /tarifs.');

        return $token;
    }

    /**
     * Clic sur « S'abonner maintenant » (plan mensuel) : POST /subscribe/monthly.
     */
    private function postSubscribe(string $token): void
    {
        $this->client->request('POST', '/subscribe/monthly', ['_token' => $token]);
    }

    /**
     * Vérifie le message flash affiché sur la page, puis les règles d'écriture de
     * toute la page (message compris).
     *
     * @param 'info'|'error' $type niveau du message (classe CSS .flash--info, .flash--error)
     */
    private function assertFlashOnPage(string $type, string $expected, string $where): void
    {
        $this->assertResponseIsSuccessful();

        $flash = $this->client->getCrawler()->filter('.flash--' . $type);
        $this->assertCount(1, $flash, sprintf('Un seul message « %s » attendu sur %s.', $type, $where));
        $this->assertSame($expected, $this->normalize($flash->text()));

        $this->assertWritingRules($this->pageText(), $where);
    }

    /**
     * Vérifie les règles d'écriture du dépôt sur un texte affiché à un·e artiste.
     *
     * Nom de l'association : « Bazaart », jamais « BazaArt ». La comparaison tient
     * compte des majuscules : « BAZAART » (texte en capitales) reste permis.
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

        $this->assertStringNotContainsString(
            'BazaArt',
            $text,
            sprintf('« BazaArt » sur %s (écrire « Bazaart ») : « %s »', $where, $text)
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
