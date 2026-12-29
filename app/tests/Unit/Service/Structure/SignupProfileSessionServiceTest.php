<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\Enum\SignupProfileType;
use App\Service\SignupProfileSessionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * SignupProfileSessionService (ADR-0046, D2) : le choix « Artiste » ou « Structure »
 * (valeur technique 'organisation') fait sur le bouton Google, gardé en session le
 * temps de l'aller-retour chez Google.
 *
 * Vraie session Symfony sur un stockage en mémoire (MockArraySessionStorage) : aucun
 * cookie, aucune base de données.
 *
 * Règles vérifiées :
 *   - liste blanche : seul « Structure » est mémorisé, tout le reste efface la clé ;
 *   - pull() ne sert qu'une fois et renvoie « Artiste » par défaut ;
 *   - le signal « compte existant » ne sert qu'une fois, et seul true compte.
 */
class SignupProfileSessionServiceTest extends TestCase
{
    private Session $session;
    private SignupProfileSessionService $service;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->service = new SignupProfileSessionService();
    }

    public function testChoixStructureEstMemoriseEtNeSertQuUneFois(): void
    {
        $this->service->remember($this->session, SignupProfileType::Organisation);

        self::assertSame('organisation', $this->session->get(SignupProfileSessionService::SESSION_KEY));

        self::assertSame(SignupProfileType::Organisation, $this->service->pull($this->session));
        self::assertFalse($this->session->has(SignupProfileSessionService::SESSION_KEY), 'pull() efface le choix.');
        // Un second passage (nouvelle connexion Google) ne retrouve plus le choix.
        self::assertSame(SignupProfileType::Artist, $this->service->pull($this->session));
    }

    public function testChoixArtisteEffaceUnChoixPrecedent(): void
    {
        // Bouton « Structure » cliqué, puis bouton Google de la page de connexion
        // (sans paramètre, donc « Artiste ») : l'ancien choix ne doit pas resservir.
        $this->service->remember($this->session, SignupProfileType::Organisation);
        $this->service->remember($this->session, SignupProfileType::Artist);

        self::assertFalse($this->session->has(SignupProfileSessionService::SESSION_KEY));
        self::assertSame(SignupProfileType::Artist, $this->service->pull($this->session));
    }

    public function testSansChoixLeDefautEstArtiste(): void
    {
        self::assertSame(SignupProfileType::Artist, $this->service->pull($this->session));
        self::assertFalse($this->session->has(SignupProfileSessionService::SESSION_KEY));
    }

    /**
     * Valeur inattendue en session (session ancienne ou trafiquée) : « Artiste », et
     * la clé est effacée.
     */
    #[DataProvider('unknownValueProvider')]
    public function testValeurInconnueEnSessionDonneArtiste(mixed $value): void
    {
        $this->session->set(SignupProfileSessionService::SESSION_KEY, $value);

        self::assertSame(SignupProfileType::Artist, $this->service->pull($this->session));
        self::assertFalse($this->session->has(SignupProfileSessionService::SESSION_KEY));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unknownValueProvider(): iterable
    {
        yield 'autre chaîne'            => ['admin'];
        yield 'majuscule'               => ['Organisation'];
        yield 'valeur Artist'           => ['artiste'];
        yield 'chaîne vide'             => [''];
        yield 'tableau'                 => [['organisation']];
        yield 'booléen'                 => [true];
        yield 'nombre'                  => [1];
    }

    public function testSignalCompteExistantNeSertQuUneFois(): void
    {
        self::assertFalse($this->service->pullExistingAccount($this->session), 'Pas de signal par défaut.');

        $this->service->markExistingAccount($this->session);

        self::assertTrue($this->session->get(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
        self::assertTrue($this->service->pullExistingAccount($this->session));
        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY), 'Le signal est effacé.');
        self::assertFalse($this->service->pullExistingAccount($this->session), 'Le message ne s\'affiche qu\'une fois.');
    }

    public function testSignalCompteExistantNAccepteQueTrue(): void
    {
        // Comparaison stricte : une valeur « vraie » d'un autre type ne compte pas.
        $this->session->set(SignupProfileSessionService::EXISTING_ACCOUNT_KEY, '1');

        self::assertFalse($this->service->pullExistingAccount($this->session));
        self::assertFalse($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
    }

    public function testLesDeuxClesSontIndependantes(): void
    {
        $this->service->remember($this->session, SignupProfileType::Organisation);
        $this->service->markExistingAccount($this->session);

        // Lire le choix n'efface pas le signal, et inversement.
        self::assertSame(SignupProfileType::Organisation, $this->service->pull($this->session));
        self::assertTrue($this->session->has(SignupProfileSessionService::EXISTING_ACCOUNT_KEY));
        self::assertTrue($this->service->pullExistingAccount($this->session));
    }
}
