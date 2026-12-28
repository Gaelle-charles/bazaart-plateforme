<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\Enum\SignupProfileType;
use App\Service\PendingVerificationSessionService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * PendingVerificationSessionService : adresse en attente de confirmation et choix
 * d'inscription fait dans ce navigateur, qui donnent le pronom de la page
 * « Vérifiez votre boîte mail » (décision de Gaëlle du 19/12/2026, ADR-0046).
 *
 * Vraie session Symfony sur un stockage en mémoire (MockArraySessionStorage) : aucun
 * cookie, aucune base de données.
 *
 * Règles vérifiées :
 *   - « Structure » donne « vous », « Artiste » donne « tu » ;
 *   - sans inscription dans ce navigateur, ou pour une autre adresse : neutre (null) ;
 *   - un lien expiré pour une autre adresse efface le choix (il ne prouve rien) ;
 *   - une fois l'adresse confirmée, plus rien n'est retenu.
 */
class PendingVerificationSessionServiceTest extends TestCase
{
    private Session $session;
    private PendingVerificationSessionService $service;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->service = new PendingVerificationSessionService();
    }

    public function testInscriptionStructureDonneVous(): void
    {
        $this->service->rememberSignup($this->session, 'contact@structure.fr', SignupProfileType::Organisation);

        self::assertSame('contact@structure.fr', $this->service->email($this->session));
        self::assertSame(PendingVerificationSessionService::VOICE_VOUS, $this->service->voice($this->session));
        // Renvoi vers l'adresse de l'inscription : même pronom.
        self::assertSame(
            PendingVerificationSessionService::VOICE_VOUS,
            $this->service->voice($this->session, 'contact@structure.fr'),
        );
    }

    public function testInscriptionArtisteDonneTu(): void
    {
        $this->service->rememberSignup($this->session, 'awa@test.fr', SignupProfileType::Artist);

        self::assertSame(PendingVerificationSessionService::VOICE_TU, $this->service->voice($this->session));
        self::assertSame(PendingVerificationSessionService::VOICE_TU, $this->service->voice($this->session, 'awa@test.fr'));
    }

    public function testNouvelleInscriptionRemplaceLaPrecedente(): void
    {
        $this->service->rememberSignup($this->session, 'contact@structure.fr', SignupProfileType::Organisation);
        $this->service->rememberSignup($this->session, 'awa@test.fr', SignupProfileType::Artist);

        self::assertSame('awa@test.fr', $this->service->email($this->session));
        self::assertSame(PendingVerificationSessionService::VOICE_TU, $this->service->voice($this->session));
    }

    public function testSansInscriptionDansCeNavigateurLaPageResteNeutre(): void
    {
        self::assertNull($this->service->email($this->session));
        self::assertNull($this->service->voice($this->session));
        self::assertNull($this->service->voice($this->session, 'quelqu.un@test.fr'));
    }

    public function testAutreAdresseQueCelleDeLInscriptionResteNeutre(): void
    {
        // Le pronom ne vient jamais du compte de l'adresse saisie (anti-énumération) :
        // pour une autre adresse, rien n'est connu.
        $this->service->rememberSignup($this->session, 'contact@structure.fr', SignupProfileType::Organisation);

        self::assertNull($this->service->voice($this->session, 'autre@test.fr'));
        // Comparaison exacte, comme la recherche du compte au renvoi.
        self::assertNull($this->service->voice($this->session, 'Contact@structure.fr'));
    }

    public function testLienExpirePourLaMemeAdresseGardeLePronom(): void
    {
        // Inscription « Structure » puis clic, dans ce même navigateur, sur un lien expiré.
        $this->service->rememberSignup($this->session, 'contact@structure.fr', SignupProfileType::Organisation);
        $this->service->rememberAddressFromLink($this->session, 'contact@structure.fr');

        self::assertSame('contact@structure.fr', $this->service->email($this->session));
        self::assertSame(PendingVerificationSessionService::VOICE_VOUS, $this->service->voice($this->session));
    }

    public function testLienExpirePourUneAutreAdresseEffaceLeChoix(): void
    {
        // Le lien d'un autre compte ne dit rien de la personne qui l'ouvre : page neutre.
        $this->service->rememberSignup($this->session, 'contact@structure.fr', SignupProfileType::Organisation);
        $this->service->rememberAddressFromLink($this->session, 'autre@test.fr');

        self::assertSame('autre@test.fr', $this->service->email($this->session));
        self::assertNull($this->service->voice($this->session));
        self::assertFalse($this->session->has(PendingVerificationSessionService::PROFILE_KEY));

        // Sans inscription dans ce navigateur : adresse retenue, page neutre.
        $fresh = new Session(new MockArraySessionStorage());
        $this->service->rememberAddressFromLink($fresh, 'autre@test.fr');

        self::assertSame('autre@test.fr', $this->service->email($fresh));
        self::assertNull($this->service->voice($fresh));
    }

    public function testAdresseConfirmeeNeLaissePlusRien(): void
    {
        $this->service->rememberSignup($this->session, 'contact@structure.fr', SignupProfileType::Organisation);
        $this->service->forget($this->session);

        self::assertNull($this->service->email($this->session));
        self::assertNull($this->service->voice($this->session));
        self::assertFalse($this->session->has(PendingVerificationSessionService::EMAIL_KEY));
        self::assertFalse($this->session->has(PendingVerificationSessionService::PROFILE_KEY));
    }

    public function testValeursInattenduesEnSessionDonnentNeutre(): void
    {
        // Session écrite avant ce service (adresse seule, sans choix) : neutre.
        $this->session->set(PendingVerificationSessionService::EMAIL_KEY, 'ancienne@test.fr');
        self::assertSame('ancienne@test.fr', $this->service->email($this->session));
        self::assertNull($this->service->voice($this->session));

        // Choix inconnu, ou adresse d'un autre type : rien n'est retenu.
        $this->session->set(PendingVerificationSessionService::PROFILE_KEY, 'autre');
        self::assertNull($this->service->voice($this->session));

        $this->session->set(PendingVerificationSessionService::EMAIL_KEY, ['pas', 'une', 'chaine']);
        self::assertNull($this->service->email($this->session));
        $this->session->set(PendingVerificationSessionService::EMAIL_KEY, '');
        self::assertNull($this->service->email($this->session));
    }
}
