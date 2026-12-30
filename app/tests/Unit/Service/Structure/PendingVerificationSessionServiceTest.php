<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\Entity\User;
use App\Enum\SignupProfileType;
use App\Service\PendingVerificationSessionService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * PendingVerificationSessionService : adresse en attente de confirmation et choix
 * d'inscription fait dans ce navigateur, qui donnent le pronom de la page
 * « Vérifiez votre boîte mail » (décision de Gaëlle du 19/12/2026, ADR-0046), et
 * compte créé dans ce navigateur, seul connecté directement par son lien de
 * confirmation (décision de Gaëlle du 29/12/2026, ADR-0043).
 *
 * Vraie session Symfony sur un stockage en mémoire (MockArraySessionStorage) : aucun
 * cookie, aucune base de données.
 *
 * Règles vérifiées :
 *   - « Structure » donne « vous », « Artiste » donne « tu » ;
 *   - sans inscription dans ce navigateur, ou pour une autre adresse : neutre (null) ;
 *   - la même adresse avec d'autres majuscules garde le pronom (ADR-0045) ;
 *   - un lien expiré pour une autre adresse efface le choix (il ne prouve rien) ;
 *   - seul le dernier compte créé dans ce navigateur y est reconnu, jamais un compte
 *     dont on a seulement ouvert un lien ;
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
        $this->service->rememberSignup($this->session, $this->account('contact@structure.fr'), SignupProfileType::Organisation);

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
        $this->service->rememberSignup($this->session, $this->account('awa@test.fr'), SignupProfileType::Artist);

        self::assertSame(PendingVerificationSessionService::VOICE_TU, $this->service->voice($this->session));
        self::assertSame(PendingVerificationSessionService::VOICE_TU, $this->service->voice($this->session, 'awa@test.fr'));
    }

    public function testNouvelleInscriptionRemplaceLaPrecedente(): void
    {
        $first  = $this->account('contact@structure.fr', 42);
        $second = $this->account('awa@test.fr', 43);

        $this->service->rememberSignup($this->session, $first, SignupProfileType::Organisation);
        $this->service->rememberSignup($this->session, $second, SignupProfileType::Artist);

        self::assertSame('awa@test.fr', $this->service->email($this->session));
        self::assertSame(PendingVerificationSessionService::VOICE_TU, $this->service->voice($this->session));

        // Seul le dernier compte créé ici est reconnu au clic sur son lien.
        self::assertTrue($this->service->isSignupBrowserFor($this->session, $second));
        self::assertFalse($this->service->isSignupBrowserFor($this->session, $first));
    }

    // ─── Compte créé dans ce navigateur (29/12/2026, ADR-0043) ──────────────

    public function testInscriptionMarqueLeCompteCreeDansCeNavigateur(): void
    {
        $account = $this->account('awa@test.fr', 42);
        $this->service->rememberSignup($this->session, $account, SignupProfileType::Artist);

        self::assertTrue($this->service->isSignupBrowserFor($this->session, $account));
        // Le même compte, relu en base (autre objet, même identifiant) : reconnu.
        self::assertTrue($this->service->isSignupBrowserFor($this->session, $this->account('awa@test.fr', 42)));
        // Un autre compte, même avec la même adresse : non.
        self::assertFalse($this->service->isSignupBrowserFor($this->session, $this->account('awa@test.fr', 7)));
        // Un compte sans identifiant (pas encore enregistré) : jamais.
        self::assertFalse($this->service->isSignupBrowserFor($this->session, (new User())->setEmail('awa@test.fr')));
    }

    public function testSansInscriptionDansCeNavigateurAucunCompteNEstReconnu(): void
    {
        // Le navigateur de la vraie propriétaire de l'adresse, qui n'a rien rempli.
        self::assertFalse($this->service->isSignupBrowserFor($this->session, $this->account('awa@test.fr', 42)));
    }

    public function testCompteSansIdentifiantEffaceLaMarqueDeLInscriptionPrecedente(): void
    {
        // Ne devrait pas arriver (AuthService::register() enregistre le compte avant
        // de le rendre) : par prudence, l'ancienne marque ne doit pas survivre.
        $previous = $this->account('contact@structure.fr', 42);
        $this->service->rememberSignup($this->session, $previous, SignupProfileType::Organisation);
        $this->service->rememberSignup($this->session, (new User())->setEmail('awa@test.fr'), SignupProfileType::Artist);

        self::assertFalse($this->service->isSignupBrowserFor($this->session, $previous));
        self::assertFalse($this->session->has(PendingVerificationSessionService::SIGNUP_ACCOUNT_KEY));
    }

    public function testUnLienExpireNeMarqueJamaisLeCompte(): void
    {
        // Lien expiré ouvert dans un navigateur sans inscription : l'adresse est
        // gardée pour le bouton « Renvoyer », mais le compte n'est pas marqué.
        $this->service->rememberAddressFromLink($this->session, 'awa@test.fr');

        self::assertSame('awa@test.fr', $this->service->email($this->session));
        self::assertFalse($this->service->isSignupBrowserFor($this->session, $this->account('awa@test.fr', 42)));
    }

    public function testUnLienExpireDUnAutreCompteGardeLaMarqueDeLInscription(): void
    {
        // Ce navigateur a créé le compte 42, puis ouvre le lien expiré du compte 43 :
        // le compte 42 reste celui créé ici, le 43 n'est pas reconnu.
        $created = $this->account('contact@structure.fr', 42);
        $this->service->rememberSignup($this->session, $created, SignupProfileType::Organisation);
        $this->service->rememberAddressFromLink($this->session, 'autre@test.fr');

        self::assertTrue($this->service->isSignupBrowserFor($this->session, $created));
        self::assertFalse($this->service->isSignupBrowserFor($this->session, $this->account('autre@test.fr', 43)));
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
        $this->service->rememberSignup($this->session, $this->account('contact@structure.fr'), SignupProfileType::Organisation);

        self::assertNull($this->service->voice($this->session, 'autre@test.fr'));
    }

    public function testMemeAdresseAvecDAutresMajusculesGardeLePronom(): void
    {
        // ADR-0045 : deux adresses qui ne diffèrent que par les majuscules sont la
        // même adresse, comme pour la recherche du compte au renvoi et la limite de
        // renvois. Retaper son adresse autrement garde le pronom de l'inscription.
        $this->service->rememberSignup($this->session, $this->account('Contact@Structure.fr'), SignupProfileType::Organisation);

        self::assertSame(
            PendingVerificationSessionService::VOICE_VOUS,
            $this->service->voice($this->session, 'contact@structure.fr'),
        );
        self::assertSame(
            PendingVerificationSessionService::VOICE_VOUS,
            $this->service->voice($this->session, 'CONTACT@STRUCTURE.FR'),
        );

        // Lien expiré du même compte, adresse écrite avec d'autres majuscules : le
        // choix d'inscription reste.
        $this->service->rememberAddressFromLink($this->session, 'contact@structure.fr');

        self::assertSame('contact@structure.fr', $this->service->email($this->session));
        self::assertSame(PendingVerificationSessionService::VOICE_VOUS, $this->service->voice($this->session));
    }

    public function testLienExpirePourLaMemeAdresseGardeLePronom(): void
    {
        // Inscription « Structure » puis clic, dans ce même navigateur, sur un lien expiré.
        $this->service->rememberSignup($this->session, $this->account('contact@structure.fr'), SignupProfileType::Organisation);
        $this->service->rememberAddressFromLink($this->session, 'contact@structure.fr');

        self::assertSame('contact@structure.fr', $this->service->email($this->session));
        self::assertSame(PendingVerificationSessionService::VOICE_VOUS, $this->service->voice($this->session));
    }

    public function testLienExpirePourUneAutreAdresseEffaceLeChoix(): void
    {
        // Le lien d'un autre compte ne dit rien de la personne qui l'ouvre : page neutre.
        $this->service->rememberSignup($this->session, $this->account('contact@structure.fr'), SignupProfileType::Organisation);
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
        $account = $this->account('contact@structure.fr');
        $this->service->rememberSignup($this->session, $account, SignupProfileType::Organisation);
        $this->service->forget($this->session);

        self::assertNull($this->service->email($this->session));
        self::assertNull($this->service->voice($this->session));
        self::assertFalse($this->service->isSignupBrowserFor($this->session, $account));
        self::assertFalse($this->session->has(PendingVerificationSessionService::EMAIL_KEY));
        self::assertFalse($this->session->has(PendingVerificationSessionService::PROFILE_KEY));
        self::assertFalse($this->session->has(PendingVerificationSessionService::SIGNUP_ACCOUNT_KEY));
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

        // Marque du compte écrite autrement qu'en entier : ne reconnaît rien
        // (comparaison stricte).
        $account = $this->account('awa@test.fr', 42);
        $this->session->set(PendingVerificationSessionService::SIGNUP_ACCOUNT_KEY, '42');
        self::assertFalse($this->service->isSignupBrowserFor($this->session, $account));
        $this->session->set(PendingVerificationSessionService::SIGNUP_ACCOUNT_KEY, [42]);
        self::assertFalse($this->service->isSignupBrowserFor($this->session, $account));
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /**
     * Compte que l'inscription vient d'enregistrer : adresse et identifiant.
     * Pas de setId() sur une entité Doctrine : réflexion, comme dans les autres tests.
     */
    private function account(string $email, int $id = 42): User
    {
        $account = (new User())->setEmail($email);
        (new \ReflectionProperty(User::class, 'id'))->setValue($account, $id);

        return $account;
    }
}
