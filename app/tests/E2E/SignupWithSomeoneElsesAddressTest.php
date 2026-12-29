<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\User;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use League\OAuth2\Client\Provider\GoogleUser;
use League\OAuth2\Client\Token\AccessToken;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Http\RateLimiter\DefaultLoginRateLimiter;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * SignupWithSomeoneElsesAddressTest — inscription avec l'adresse d'une autre personne
 * (défaut venu de main, vu à la relecture du 28/12/2026 ; corrigé selon la décision
 * de Gaëlle du 29/12/2026, complément d'ADR-0043).
 *
 * Le défaut corrigé :
 *   Quelqu'un (« le créateur ») s'inscrit avec l'adresse d'une autre personne (« la
 *   propriétaire ») et un mot de passe de son choix. Le lien de confirmation arrive
 *   dans la boîte de la propriétaire. Avant, ouvrir ce lien confirmait l'adresse et
 *   connectait la propriétaire… dans un compte qui gardait le mot de passe du
 *   créateur : il pouvait s'y connecter à son tour et lire ce qu'elle y mettait
 *   (messages, candidatures, notes de Mon atelier, coordonnées de versement).
 *
 * Ce qui décide maintenant (AuthController::verifyEmail()) :
 *   - le navigateur de l'inscription est connecté dès le clic, comme avant ;
 *   - ailleurs, le lien demande le mot de passe choisi à l'inscription. Sans lui,
 *     rien ne change, et « Mot de passe oublié » remplace le mot de passe ET
 *     confirme l'adresse ;
 *   - le lien valable d'un compte déjà confirmé ne connecte plus personne.
 *
 * Et aucune réponse ne dit si un compte existe, ni s'il est artiste ou structure
 * (ADR-0046, point 11) : la page du mot de passe est neutre, la même pour les deux
 * types de compte, sans l'adresse ; le créateur reçoit le même refus avant et après
 * le clic de la propriétaire, puis, après la réinitialisation, le même refus que
 * pour une adresse sans compte.
 *
 * Scénarios :
 *   1. Le scénario complet : inscription du créateur, clic de la propriétaire,
 *      connexion du créateur refusée, « Mot de passe oublié », connexion du créateur
 *      refusée comme pour une adresse inconnue, connexion de la propriétaire.
 *   2. Google reste refusé après le clic de la propriétaire.
 *   3. Le navigateur de l'inscription est connecté dès le clic, même si le lien a
 *      d'abord été ouvert ailleurs.
 *   4. Ailleurs, le bon mot de passe confirme et connecte ; l'intention matching du
 *      lien est gardée (ADR-0033).
 *   5. Un mauvais mot de passe, un champ vide ou un formulaire sans jeton ne
 *      confirment rien.
 *   6. La page du mot de passe et son message d'erreur sont les mêmes pour un
 *      artiste et pour une structure.
 *   7. Compte déjà confirmé : un lien valable répond comme un lien trafiqué.
 *   8. Lien trafiqué envoyé avec le bon mot de passe : rien n'est confirmé.
 *   9. Trop d'essais : refus, même avec le bon mot de passe.
 *
 * Conventions des E2E : redirections non suivies, jetons CSRF lus dans le HTML,
 * « autre navigateur » = $this->client->restart() (plus de cookie, donc plus de
 * session). Le lien est lu dans la version texte de l'email, juste après la requête
 * qui l'envoie (même lecture que StructureSignupTest::lastVerifyUrl()).
 *
 * Les refus de connexion sont comptés par la limite de connexions
 * (login_throttling : 5 échecs par adresse, 25 par adresse IP, en 15 minutes,
 * compteurs gardés dans Redis d'un lancement à l'autre) : tearDown() remet à zéro
 * les compteurs des adresses utilisées ici, pour que relancer ces tests ne les
 * bloque pas, et ne bloque pas les tests suivants.
 */
class SignupWithSomeoneElsesAddressTest extends AbstractE2ETestCase
{
    /** Adresse de la propriétaire, utilisée par le créateur pour s'inscrire. */
    private const string OWNER_EMAIL = 'proprietaire@test.fr';

    /** Adresse sans compte, pour comparer les refus de connexion. */
    private const string UNKNOWN_EMAIL = 'personne@test.fr';

    /** Mot de passe choisi par le créateur à l'inscription. */
    private const string CREATOR_PASSWORD = 'Createur12!';

    /** Mot de passe choisi par la propriétaire avec « Mot de passe oublié ». */
    private const string OWNER_PASSWORD = 'Proprietaire34!';

    /** Message de la page du mot de passe (AuthController::askRegistrationPassword()). */
    private const string WRONG_PASSWORD_MESSAGE = 'Ce mot de passe ne correspond pas à celui choisi à l\'inscription.';

    /** Message d'un compte confirmé, lien valable ou non (AuthController::redirectToLoginAsAlreadyConfirmed()). */
    private const string ALREADY_CONFIRMED_MESSAGE = 'Ce compte est déjà confirmé. Il ne reste plus qu\'à se connecter.';

    /** Adresse de la (fausse) page de connexion de Google. */
    private const string GOOGLE_AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    /** @var list<string> adresses dont les refus de connexion sont effacés à la fin du test */
    private array $loginAttemptsToForget = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Base vidée avant chaque test : chaque test crée ses comptes (users.email est UNIQUE).
        $this->purgeDatabase();
    }

    protected function tearDown(): void
    {
        // Avant parent::tearDown(), qui arrête le noyau (plus de conteneur après).
        $this->forgetLoginAttempts();

        parent::tearDown();
    }

    // ─── 1. Le scénario complet ──────────────────────────────────────────────

    public function testScenarioComplet_LeCreateurNEntreJamaisDansLeCompte(): void
    {
        // ── Le créateur s'inscrit avec l'adresse de la propriétaire ──────────
        $link      = $this->registerFromThisBrowser(self::OWNER_EMAIL, self::CREATOR_PASSWORD, 'artiste');
        $accountId = $this->accountId(self::OWNER_EMAIL);

        // Avant tout clic, sa connexion est refusée : adresse pas encore confirmée.
        $this->client->restart();
        $refusalBeforeClick = $this->loginRefusal(self::OWNER_EMAIL, self::CREATOR_PASSWORD);
        self::assertStringContainsString('pas encore confirmée', $refusalBeforeClick);

        // ── La propriétaire ouvre le lien, sur un autre appareil ─────────────
        $this->client->restart();
        $this->client->request('GET', $link);
        $this->assertResponseIsSuccessful();
        $this->assertPasswordStepPage();
        $this->assertPageDoesNotContain(self::OWNER_EMAIL);

        // Elle ne connaît pas ce mot de passe : elle essaie le sien, refusé.
        $this->submitPasswordStep('MonMotDePasse56!');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.auth-error', self::WRONG_PASSWORD_MESSAGE);

        // Rien n'a changé : adresse pas confirmée, mot de passe du créateur, et
        // personne n'est connecté.
        $account = $this->reloadAccount($accountId);
        self::assertFalse($account->isVerified(), 'Le lien seul ne confirme pas l\'adresse dans un autre navigateur.');
        self::assertTrue($this->hasher()->isPasswordValid($account, self::CREATOR_PASSWORD));
        $this->assertNotLoggedIn('Le lien seul ne doit connecter personne dans un autre navigateur.');

        // ── Le créateur essaie de se connecter : même refus qu'avant le clic ──
        $this->client->restart();
        self::assertSame(
            $refusalBeforeClick,
            $this->loginRefusal(self::OWNER_EMAIL, self::CREATOR_PASSWORD),
            'Le créateur ne doit pas pouvoir savoir que la propriétaire a ouvert le lien.',
        );

        // ── La propriétaire passe par « Mot de passe oublié » ────────────────
        $this->client->restart();
        $this->resetPasswordThroughEmail(self::OWNER_EMAIL, self::OWNER_PASSWORD);

        $account = $this->reloadAccount($accountId);
        self::assertTrue($account->isVerified(), 'Le lien de réinitialisation prouve l\'accès à la boîte : l\'adresse est confirmée.');
        self::assertFalse($this->hasher()->isPasswordValid($account, self::CREATOR_PASSWORD), 'Le mot de passe du créateur ne sert plus.');

        // ── Le créateur essaie encore : même refus que pour une adresse sans compte ──
        $this->client->restart();
        $creatorRefusal = $this->loginRefusal(self::OWNER_EMAIL, self::CREATOR_PASSWORD);
        $this->client->restart();
        $unknownRefusal = $this->loginRefusal(self::UNKNOWN_EMAIL, self::CREATOR_PASSWORD);
        self::assertSame(
            $unknownRefusal,
            $creatorRefusal,
            'Le refus fait au créateur ne doit pas dire qu\'un compte existe à cette adresse.',
        );

        // ── La propriétaire se connecte avec son propre mot de passe ─────────
        $this->client->restart();
        $this->loginThroughForm(self::OWNER_EMAIL, self::OWNER_PASSWORD);
        $this->assertResponseRedirects('/dashboard');

        // ── Le vieux lien, ouvert de nouveau ailleurs : ne connecte personne ──
        $this->client->restart();
        $this->client->request('GET', $link);
        $this->assertResponseRedirects('/login');
        $this->assertNotLoggedIn('Le lien d\'un compte confirmé ne doit plus connecter personne.');
    }

    // ─── 2. Google reste refusé ──────────────────────────────────────────────

    /**
     * Un compte confirmé s'ouvre avec Google sans mot de passe (GoogleAuthenticator) :
     * si le clic de la propriétaire confirmait encore l'adresse, Google ouvrirait le
     * compte… et le créateur garderait son mot de passe. Le clic ne confirme plus
     * rien : Google reste refusé et mène à « Mot de passe oublié » (ADR-0043,
     * complément du 28/12/2026).
     */
    public function testGoogleResteRefuseApresLeClicDeLaProprietaire(): void
    {
        // Avant la première requête : le même conteneur sert à tout le test.
        $this->useGoogleReturning(self::OWNER_EMAIL);

        $link      = $this->registerFromThisBrowser(self::OWNER_EMAIL, self::CREATOR_PASSWORD, 'artiste');
        $accountId = $this->accountId(self::OWNER_EMAIL);

        // La propriétaire ouvre le lien sur un autre appareil : page du mot de passe.
        $this->client->restart();
        $this->client->request('GET', $link);
        $this->assertPasswordStepPage();

        // Puis « Se connecter avec Google », avec la même adresse.
        $this->client->request('GET', '/connect/google/callback?code=code-factice&state=etat-factice');
        $this->assertResponseRedirects('/mot-de-passe-oublie');

        // Toujours fermé : adresse pas confirmée, mot de passe du créateur inchangé.
        $account = $this->reloadAccount($accountId);
        self::assertFalse($account->isVerified());
        self::assertTrue($this->hasher()->isPasswordValid($account, self::CREATOR_PASSWORD));
        $this->assertNotLoggedIn('Google ne doit pas ouvrir un compte dont l\'adresse n\'est pas confirmée.');
    }

    // ─── 3. Le navigateur de l'inscription ───────────────────────────────────

    /**
     * Le cas le plus courant ne change pas : la personne s'inscrit, ouvre l'email
     * dans le même navigateur, et elle est connectée dès le clic. Même quand le lien
     * a d'abord été ouvert ailleurs (aperçu sur le téléphone, par exemple) : ouvrir
     * la page du mot de passe ne change rien au compte.
     */
    public function testLeNavigateurDeLInscriptionEstConnecteDesLeClic(): void
    {
        $link      = $this->registerFromThisBrowser('awa@test.fr', self::CREATOR_PASSWORD, 'artiste');
        $accountId = $this->accountId('awa@test.fr');

        // Le cookie de session du navigateur de l'inscription, mis de côté.
        $signupBrowserCookies = $this->client->getCookieJar()->all();

        // Lien ouvert d'abord sur un autre appareil : page du mot de passe, rien de plus.
        $this->client->restart();
        $this->client->request('GET', $link);
        $this->assertPasswordStepPage();
        self::assertFalse($this->reloadAccount($accountId)->isVerified());

        // Retour au navigateur de l'inscription : connexion directe.
        $this->client->restart();
        foreach ($signupBrowserCookies as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        $this->client->request('GET', $link);
        $this->assertResponseRedirects('/dashboard');
        self::assertTrue($this->reloadAccount($accountId)->isVerified());

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.sd-flash--success', 'Adresse email confirmée.');
    }

    // ─── 4. Ailleurs, avec le bon mot de passe ───────────────────────────────

    /**
     * Inscription venue du matching (?intent=matching) : l'intention voyage dans le
     * lien signé (ADR-0033). Ouvert sur un autre appareil, le lien demande le mot de
     * passe ; le formulaire repart vers la même adresse signée, intention comprise :
     * la personne arrive sur le matching, connectée.
     */
    public function testAilleursLeBonMotDePasseConfirmeEtConnecte_IntentionMatchingGardee(): void
    {
        $link      = $this->registerFromThisBrowser('matching@test.fr', self::CREATOR_PASSWORD, 'artiste', '?intent=matching');
        $accountId = $this->accountId('matching@test.fr');
        self::assertStringContainsString('intent=matching', $link, 'Précondition : l\'intention est dans le lien.');

        $this->client->restart();
        $this->client->request('GET', $link);
        $this->assertPasswordStepPage();

        $this->submitPasswordStep(self::CREATOR_PASSWORD);
        $this->assertResponseRedirects('/#swipe-section');
        self::assertTrue($this->reloadAccount($accountId)->isVerified());

        // Connecté : le tableau de bord s'ouvre sans passer par /login.
        $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
    }

    // ─── 5. Mauvais mot de passe, champ vide, formulaire sans jeton ──────────

    public function testMauvaisMotDePasseOuFormulaireSansJetonNeConfirmentRien(): void
    {
        $link      = $this->registerFromThisBrowser('erreur@test.fr', self::CREATOR_PASSWORD, 'artiste');
        $accountId = $this->accountId('erreur@test.fr');

        $this->client->restart();
        $this->client->request('GET', $link);

        foreach (['mauvais mot de passe' => 'Autre12345!', 'champ vide' => ''] as $label => $attempt) {
            $this->submitPasswordStep($attempt);
            $this->assertResponseIsSuccessful($label);
            $this->assertSelectorTextContains('.auth-error', self::WRONG_PASSWORD_MESSAGE, $label);
            // La page reste la même : on peut réessayer.
            $this->assertPasswordStepPage();
        }

        // Formulaire envoyé sans jeton CSRF (depuis un autre site, par exemple) :
        // refusé avant même de regarder le mot de passe, pourtant bon.
        $this->client->request('POST', $link, ['password' => self::CREATOR_PASSWORD]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.auth-error', 'La page a expiré.');

        self::assertFalse($this->reloadAccount($accountId)->isVerified(), 'Rien de tout ça ne confirme l\'adresse.');
        $this->assertNotLoggedIn('Rien de tout ça ne connecte la personne.');
    }

    // ─── 6. Même page pour un artiste et pour une structure ──────────────────

    /**
     * Le lien d'un compte structure et celui d'un compte artiste, ouverts sur un
     * autre appareil : même page, au caractère près, ni « tu » ni « vous », sans
     * l'adresse. Même chose pour le message d'un mauvais mot de passe.
     */
    public function testLaPageDuMotDePasseEstLaMemePourUnArtisteEtUneStructure(): void
    {
        $links = [
            'artiste'   => $this->registerFromThisBrowser('tu-page@test.fr', self::CREATOR_PASSWORD, 'artiste'),
            'structure' => $this->registerFromThisBrowser('vous-page@test.fr', self::CREATOR_PASSWORD, 'organisation', '?profil=organisation'),
        ];

        $pages  = [];
        $errors = [];
        foreach ($links as $type => $link) {
            $this->client->restart();
            $this->client->request('GET', $link);
            $this->assertPasswordStepPage();
            $pages[$type] = $this->tileText();

            $this->submitPasswordStep('Autre12345!');
            $errors[$type] = $this->tileText();
        }

        self::assertSame($pages['artiste'], $pages['structure'], 'La page ne doit pas dépendre du type de compte.');
        self::assertSame($errors['artiste'], $errors['structure'], 'Le refus ne doit pas dépendre du type de compte.');

        foreach ([$pages['artiste'], $errors['artiste']] as $text) {
            self::assertDoesNotMatchRegularExpression(
                '/\b(tu|toi|ton|ta|tes|vous|votre|vos)\b/iu',
                $text,
                'La page doit rester neutre : ni « tu » ni « vous ».',
            );
            self::assertStringNotContainsString('@', $text, 'La page ne doit montrer aucune adresse.');
        }
    }

    // ─── 7. Compte déjà confirmé : lien valable comme lien trafiqué ──────────

    public function testCompteDejaConfirme_LienValableRepondCommeUnLienTrafique(): void
    {
        $link = $this->registerFromThisBrowser('deja@test.fr', self::CREATOR_PASSWORD, 'artiste');

        // Confirmé dans le navigateur de l'inscription.
        $this->client->request('GET', $link);
        $this->assertResponseRedirects('/dashboard');

        $answers = [];
        foreach (['lien valable' => $link, 'lien trafiqué' => $link . 'x'] as $label => $url) {
            $this->client->restart();
            $this->client->request('GET', $url);
            $this->assertResponseRedirects('/login', null, $label);

            $this->client->followRedirect();
            $this->assertSelectorTextContains('.auth-flash-info', self::ALREADY_CONFIRMED_MESSAGE, $label);
            $answers[$label] = $this->tileText();

            $this->assertNotLoggedIn($label . ' : personne ne doit être connecté.');
        }

        self::assertSame($answers['lien valable'], $answers['lien trafiqué'], 'La réponse ne doit pas dire si le lien était valable.');
    }

    // ─── 8. Lien trafiqué, bon mot de passe ──────────────────────────────────

    public function testLienTrafiqueAvecLeBonMotDePasseNeConfirmeRien(): void
    {
        $link      = $this->registerFromThisBrowser('trafique@test.fr', self::CREATOR_PASSWORD, 'artiste');
        $accountId = $this->accountId('trafique@test.fr');

        // Jeton CSRF lu sur la vraie page, formulaire envoyé vers un lien abîmé.
        $this->client->restart();
        $this->client->request('GET', $link);
        $csrfToken = $this->getCsrfTokenFromHtml('#verify-email-password-form input[name="_csrf_token"]');

        $this->client->request('POST', $link . 'x', [
            'password'    => self::CREATOR_PASSWORD,
            '_csrf_token' => $csrfToken,
        ]);

        // Même réponse qu'un clic sur un lien refusé : page de confirmation.
        $this->assertResponseRedirects('/verifier-email/confirmation');
        self::assertFalse($this->reloadAccount($accountId)->isVerified());

        $this->client->followRedirect();
        $this->assertSelectorTextContains('.auth-flash-error', 'Le lien de confirmation est invalide ou a expiré.');
        $this->assertPageDoesNotContain('trafique@test.fr');
    }

    // ─── 9. Trop d'essais ────────────────────────────────────────────────────

    public function testTropDEssaisBloqueMemeLeBonMotDePasse(): void
    {
        $link      = $this->registerFromThisBrowser('essais@test.fr', self::CREATOR_PASSWORD, 'artiste');
        $accountId = $this->accountId('essais@test.fr');

        $this->client->restart();
        $this->client->request('GET', $link);

        $limiter = $this->passwordStepLimiter($accountId);
        $limiter->reset();
        // 1 000 essais consommés d'un coup (limite de test) : le prochain est refusé.
        self::assertTrue($limiter->consume(1000)->isAccepted(), 'Précondition : les 1 000 essais du test sont consommés.');

        try {
            $this->submitPasswordStep(self::CREATOR_PASSWORD);
            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('.auth-error', 'Trop d\'essais.');
            $this->assertSelectorTextContains('.auth-error', 'Mot de passe oublié');
            self::assertFalse($this->reloadAccount($accountId)->isVerified(), 'Le bon mot de passe ne passe pas une fois la limite atteinte.');
        } finally {
            // Compteur relu dans le conteneur courant, puis remis à zéro pour les
            // tests suivants (les numéros de comptes reviennent à 1 à chaque test).
            $this->passwordStepLimiter($accountId)->reset();
        }
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /**
     * Inscription par le formulaire, dans le navigateur courant, puis lecture du lien
     * de confirmation envoyé.
     *
     * @param string $profileType 'artiste' ou 'organisation' (champ caché profile_type)
     * @param string $query       paramètres de la page d'inscription (?profil=…, ?intent=…)
     *
     * @return string adresse absolue du lien de confirmation signé
     */
    private function registerFromThisBrowser(string $email, string $password, string $profileType, string $query = ''): string
    {
        $this->client->request('GET', '/register' . $query);
        $this->assertResponseIsSuccessful();

        $this->client->request('POST', '/register', [
            'first_name'       => 'Awa',
            'last_name'        => 'Test',
            'email'            => $email,
            'password'         => $password,
            'confirm_password' => $password,
            'profile_type'     => $profileType,
            '_csrf_token'      => $this->getCsrfTokenFromHtml('input[name="_csrf_token"]'),
        ]);
        $this->assertResponseRedirects('/verifier-email/confirmation');
        self::assertEmailCount(1);

        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(
            1,
            preg_match('#https?://\S+/verifier-email\?\S+#', (string) $message->getTextBody(), $matches),
            'La version texte de l\'email doit contenir le lien de confirmation.',
        );

        return $matches[0];
    }

    /** La page qui demande le mot de passe, telle que n'importe quel compte la voit. */
    private function assertPasswordStepPage(): void
    {
        $this->assertResponseIsSuccessful();
        $this->assertPageTitleSame('Confirmation de l\'adresse email — Bazaart');
        $this->assertSelectorTextSame('h1.auth-title', 'Confirmation de l\'adresse email');
        $this->assertSelectorExists('#verify-email-password-form input[type="password"][name="password"]');
        $this->assertSelectorExists('#verify-email-password-form input[type="hidden"][name="_csrf_token"]');
        $this->assertSelectorExists('a[href="/mot-de-passe-oublie"]');
        // Aucun champ ne reprend l'adresse du compte.
        $this->assertSelectorNotExists('#verify-email-password-form input[name="email"]');
    }

    /** Envoie le formulaire de la page affichée, comme un navigateur (même adresse signée). */
    private function submitPasswordStep(string $password): void
    {
        $form = $this->client->getCrawler()->filter('#verify-email-password-form')->form(['password' => $password]);
        $this->client->submit($form);
    }

    /**
     * Connexion par le formulaire qui doit être refusée : texte du refus affiché sur
     * /login (l'adresse tapée remplacée par « <adresse> »), et présence ou non du
     * bouton qui renvoie un lien de confirmation. Deux refus identiques ne disent rien
     * de plus l'un que l'autre.
     */
    private function loginRefusal(string $email, string $password): string
    {
        $this->loginAttemptsToForget[] = $email;

        $this->loginThroughForm($email, $password);
        $this->assertResponseRedirects('/login', null, 'La connexion de ' . $email . ' doit être refusée.');
        $this->client->followRedirect();

        $refusal = str_replace($email, '<adresse>', $this->client->getCrawler()->filter('.auth-error')->text());
        $resend  = $this->client->getCrawler()->filter('.auth-error ~ form[action="/verifier-email/renvoyer"]')->count() > 0;

        return $refusal . ($resend ? ' [bouton « nouveau lien »]' : '');
    }

    /** « Mot de passe oublié », lien reçu par email, nouveau mot de passe. */
    private function resetPasswordThroughEmail(string $email, string $newPassword): void
    {
        $this->client->request('GET', '/mot-de-passe-oublie');
        $this->client->request('POST', '/mot-de-passe-oublie', [
            'email'       => $email,
            '_csrf_token' => $this->getCsrfTokenFromHtml('input[name="_csrf_token"]'),
        ]);
        $this->assertResponseIsSuccessful();
        self::assertEmailCount(1);

        // Chemin du lien, lu dans la version texte de l'email (même lecture que
        // GoogleUnconfirmedAccountTest::resetPathFrom()).
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(
            1,
            preg_match('#https?://[^/\s]+(/reinitialiser-mot-de-passe/[0-9a-f]+)#', (string) $message->getTextBody(), $matches),
            'La version texte de l\'email doit contenir le lien de réinitialisation.',
        );

        $this->client->request('GET', $matches[1]);
        $this->assertResponseIsSuccessful();
        $this->client->request('POST', $matches[1], [
            'password'         => $newPassword,
            'confirm_password' => $newPassword,
            '_csrf_token'      => $this->getCsrfTokenFromHtml('input[name="_csrf_token"]'),
        ]);
        $this->assertResponseRedirects('/login');
    }

    /**
     * Personne n'est connecté dans ce navigateur : une page réservée aux membres
     * renvoie vers /login.
     */
    private function assertNotLoggedIn(string $message): void
    {
        $this->client->request('GET', '/dashboard');
        $this->assertResponseRedirects('/login', null, $message);
    }

    /** Texte de la tuile de la page affichée (sans le menu ni le pied de page du site). */
    private function tileText(): string
    {
        return $this->client->getCrawler()->filter('.auth-form-wrapper')->text();
    }

    /** L'adresse n'apparaît nulle part dans la réponse (texte, champs, attributs). */
    private function assertPageDoesNotContain(string $address): void
    {
        self::assertStringNotContainsString(
            $address,
            (string) $this->client->getResponse()->getContent(),
            'La page ne doit pas montrer l\'adresse ' . $address . '.',
        );
    }

    /** Identifiant du compte de cette adresse (relu en base). */
    private function accountId(string $email): int
    {
        $this->em->clear();
        $account = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $account, sprintf('Le compte %s doit exister.', $email));

        $id = $account->getId();
        self::assertNotNull($id);

        return $id;
    }

    /** Compte relu en base (les requêtes ont vidé l'EntityManager du test). */
    private function reloadAccount(int $accountId): User
    {
        $this->em->clear();
        $account = $this->em->find(User::class, $accountId);
        self::assertInstanceOf(User::class, $account);

        return $account;
    }

    private function hasher(): UserPasswordHasherInterface
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertInstanceOf(UserPasswordHasherInterface::class, $hasher);

        return $hasher;
    }

    /**
     * Compteur des essais du mot de passe pour ce compte (verify_email_password_limiter).
     * Relu à chaque appel dans le conteneur courant : le noyau redémarre entre deux
     * requêtes, et l'état est de toute façon stocké hors du conteneur (Redis).
     */
    private function passwordStepLimiter(int $accountId): LimiterInterface
    {
        $factory = static::getContainer()->get('limiter.verify_email_password_limiter');
        self::assertInstanceOf(RateLimiterFactory::class, $factory);

        return $factory->create((string) $accountId);
    }

    /**
     * Remet à zéro les refus de connexion comptés pendant ce test (login_throttling) :
     * le compteur de chaque adresse, et celui de l'adresse IP du navigateur de test
     * (127.0.0.1), partagé par tous les tests.
     */
    private function forgetLoginAttempts(): void
    {
        $limiter = static::getContainer()->get('security.login_throttling.main.limiter');
        self::assertInstanceOf(DefaultLoginRateLimiter::class, $limiter);

        foreach (array_unique([...$this->loginAttemptsToForget, self::OWNER_EMAIL]) as $email) {
            $request = Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']);
            $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $email);
            $limiter->reset($request);
        }
    }

    /**
     * Remplace le client Google par un bouchon qui donne cette adresse (même
     * bouchon que GoogleUnconfirmedAccountTest::useGoogleReturning()) :
     *   - /connect/google : « redirection vers Google » (fausse adresse) ;
     *   - /connect/google/callback : un jeton d'accès, puis le profil Google.
     *
     * Le jeton change à chaque lancement : la limite de connexions compte les échecs
     * par identifiant, et l'identifiant d'une connexion Google est ce jeton.
     * $client->disableReboot() garde le même conteneur pour tout le test : sans lui,
     * le noyau redémarre entre deux requêtes et le bouchon disparaît.
     */
    private function useGoogleReturning(string $googleEmail): void
    {
        $googleClient = $this->createStub(OAuth2ClientInterface::class);
        $googleClient->method('redirect')->willReturn(new RedirectResponse(self::GOOGLE_AUTH_URL));
        $googleClient->method('getAccessToken')->willReturn(
            new AccessToken(['access_token' => 'jeton-factice-' . bin2hex(random_bytes(8))]),
        );
        $googleClient->method('fetchUserFromToken')->willReturn(new GoogleUser([
            'sub'   => '123456789',
            'email' => $googleEmail,
        ]));

        $clientRegistry = $this->createStub(ClientRegistry::class);
        $clientRegistry->method('getClient')->willReturn($googleClient);

        $this->client->disableReboot();
        static::getContainer()->set('knpu.oauth2.registry', $clientRegistry);
    }
}
