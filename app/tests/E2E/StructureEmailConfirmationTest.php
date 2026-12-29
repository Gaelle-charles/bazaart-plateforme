<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;

/**
 * Confirmation d'adresse en « vous » pour les structures (décision de Gaëlle du
 * 19/12/2026, ADR-0046, question 6), sur le parcours de renvoi d'ADR-0043.
 *
 * Règles vérifiées :
 *   - l'email de confirmation suit le COMPTE : « vous » pour une inscription
 *     « Structure » (objet exact, versions texte et HTML), « tu » pour un artiste,
 *     quel que soit l'endroit d'où il part (inscription, page de confirmation avec
 *     ou sans session, page de connexion) ;
 *   - la page « Vérifiez votre boîte mail » et ses messages suivent le choix fait
 *     dans CE navigateur : « vous » après une inscription « Structure », « tu » après
 *     une inscription « Artiste », formulation neutre sinon ; l'adresse retapée avec
 *     d'autres majuscules est la même adresse (ADR-0045) et garde ce pronom ;
 *   - rien de visible ne dépend du compte d'une adresse saisie (anti-énumération) :
 *     même refus de connexion pour un artiste et une structure non confirmés, page
 *     neutre pour un lien expiré ouvert dans un autre navigateur ;
 *   - un lien trafiqué ne montre jamais l'adresse d'un compte : la page garde
 *     seulement l'adresse et le pronom de l'inscription faite dans ce navigateur
 *     (faille corrigée le 28/12/2026, ADR-0043).
 *
 * Conventions des E2E : redirections non suivies, jetons CSRF lus dans le HTML,
 * « autre navigateur » = $this->client->restart(). L'email se lit juste après la
 * requête qui l'envoie (le journal des emails est vidé à la requête suivante).
 */
class StructureEmailConfirmationTest extends AbstractE2ETestCase
{
    /** Mot de passe des inscriptions et des comptes de ce fichier (politique CDC §9). */
    private const string PASSWORD = 'TestPass12!';

    private const string SUBJECT_VOUS = '[Bazaart] Confirmez votre adresse email';
    private const string SUBJECT_TU   = '[Bazaart] Confirme ton adresse email';

    protected function setUp(): void
    {
        parent::setUp();

        // Base vidée avant chaque test : chaque test crée ses propres comptes.
        $this->purgeDatabase();
    }

    // ═════════════════════════════════════════════════════════════════════
    // Inscription : email et page de confirmation
    // ═════════════════════════════════════════════════════════════════════

    public function testInscriptionStructureEnvoieUnEmailEnVous(): void
    {
        $this->register('vous-signup@test.fr', 'organisation');

        $email = $this->sentEmail();
        self::assertSame(self::SUBJECT_VOUS, $email->getSubject());
        $this->assertEmailAddressContains($email, 'to', 'vous-signup@test.fr');

        // Mêmes phrases dans les deux versions de l'email.
        foreach ([
            'Passé ce délai, vous pourrez en demander un nouveau depuis la page de connexion.',
            'Une fois votre adresse confirmée, vous pourrez présenter votre structure à l\'équipe Bazaart.',
            'Vous n\'avez pas créé de compte sur Bazaart ?',
            'Ignorez simplement cet email.',
            'Bazaart, Pôle Lab',
        ] as $sentence) {
            $this->assertEmailTextBodyContains($email, $sentence);
            $this->assertEmailHtmlBodyContains($email, $sentence);
        }
        $this->assertEmailTextBodyContains($email, 'BAZAART : confirmez votre adresse email');
        $this->assertEmailHtmlBodyContains($email, 'Pour activer votre compte, confirmez votre adresse email en cliquant sur le bouton ci-dessous.');
        $this->assertEmailHtmlBodyContains($email, 'copiez-collez ce lien dans votre navigateur');
        $this->assertEmailHtmlBodyContains($email, 'Vous recevez cet email');
        $this->assertEmailHtmlBodyContains($email, '<title>Confirmez votre adresse email Bazaart</title>');
        $this->assertNoTutoiement($email);

        // Page de confirmation : en « vous », comme le formulaire d'inscription « Structure ».
        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertPageTitleSame('Vérifiez votre boîte mail — Bazaart');
        $this->assertSelectorTextSame('h1.auth-title', 'Vérifiez votre boîte mail');
        $this->assertSelectorTextContains('.auth-email-highlight', 'vous-signup@test.fr');
        $this->assertSelectorTextContains('.auth-hint', 'Vous n\'avez pas reçu l\'email ? Vérifiez votre dossier de spams');
        $this->assertSelectorTextContains('.auth-hint', '24 heures');
        $this->assertSelectorTextNotContains('.auth-form-wrapper', 'Vérifie ta');
        $this->assertSelectorTextNotContains('.auth-form-wrapper', 'Tu n\'as pas reçu');
    }

    /** Non-régression : l'inscription « Artiste » garde le « tu », email et page. */
    public function testInscriptionArtisteGardeLeTutoiement(): void
    {
        $this->register('tu-signup@test.fr', 'artiste');

        $email = $this->sentEmail();
        self::assertSame(self::SUBJECT_TU, $email->getSubject());
        foreach ([
            'Pour activer ton compte',
            'Passé ce délai, tu pourras en demander un nouveau depuis la page de connexion.',
            'Tu n\'as pas créé de compte sur Bazaart ?',
            'Ignore simplement cet email.',
        ] as $sentence) {
            $this->assertEmailTextBodyContains($email, $sentence);
            $this->assertEmailHtmlBodyContains($email, $sentence);
        }
        $this->assertEmailTextBodyContains($email, 'BAZAART : confirme ton adresse email');
        $this->assertEmailHtmlBodyContains($email, 'Tu reçois cet email');
        foreach (['votre compte', 'Vous n\'avez pas', 'présenter votre structure'] as $sentence) {
            $this->assertEmailTextBodyNotContains($email, $sentence);
            $this->assertEmailHtmlBodyNotContains($email, $sentence);
        }

        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->client->followRedirect();
        $this->assertPageTitleSame('Vérifie ta boîte mail — Bazaart');
        $this->assertSelectorTextSame('h1.auth-title', 'Vérifie ta boîte mail');
        $this->assertSelectorTextContains('.auth-hint', 'Tu n\'as pas reçu l\'email ?');
        $this->assertSelectorTextNotContains('.auth-form-wrapper', 'Vérifiez');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Renvoi du lien
    // ═════════════════════════════════════════════════════════════════════

    /** Bouton « Renvoyer » de la page, juste après l'inscription : tout reste en « vous ». */
    public function testRenvoiDepuisLaPageDeConfirmationResteEnVous(): void
    {
        $this->register('vous-renvoi@test.fr', 'organisation');
        $this->client->followRedirect();
        $csrfToken = $this->getCsrfTokenFromHtml('form[action="/verifier-email/renvoyer"] input[name="_csrf_token"]');

        // Le formulaire envoie l'adresse de la session dans un champ caché.
        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => 'vous-renvoi@test.fr',
            '_csrf_token' => $csrfToken,
        ]);

        $email = $this->sentEmail();
        self::assertSame(self::SUBJECT_VOUS, $email->getSubject());
        $this->assertEmailTextBodyContains($email, 'Une fois votre adresse confirmée');

        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.auth-flash-success', 'vous-renvoi@test.fr');
        $this->assertSelectorTextContains('.auth-flash-success', 'Pensez à regarder dans vos spams.');
        $this->assertSelectorTextSame('h1.auth-title', 'Vérifiez votre boîte mail');
    }

    /**
     * Autre appareil (session vide) : l'email part en « vous » (il suit le compte), mais
     * la page et son message restent neutres (rien ne dit qui a saisi l'adresse).
     */
    public function testRenvoiSansSessionEnvoieUnEmailEnVousSurUnePageNeutre(): void
    {
        $this->createUnverifiedStructure('vous-sans-session@test.fr');

        $this->client->request('GET', '/verifier-email/confirmation');
        $this->assertPageTitleSame('Recevoir un nouveau lien — Bazaart');
        $this->assertSelectorTextContains('.auth-subtitle', 'Saisir l\'adresse email du compte');
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => 'vous-sans-session@test.fr',
            '_csrf_token' => $csrfToken,
        ]);

        $email = $this->sentEmail();
        self::assertSame(self::SUBJECT_VOUS, $email->getSubject());
        $this->assertEmailHtmlBodyContains($email, 'Pour activer votre compte');

        $this->client->followRedirect();
        $this->assertSelectorTextContains('.auth-flash-success', 'L\'email peut arriver dans le dossier des spams.');
        $this->assertSelectorTextNotContains('.auth-flash-success', 'Pense');
        $this->assertSelectorTextSame('h1.auth-title', 'Recevoir un nouveau lien');
    }

    /** Bouton « Recevoir un nouveau lien de confirmation » de la page de connexion. */
    public function testRenvoiDepuisLaConnexionEnvoieUnEmailEnVous(): void
    {
        $this->createUnverifiedStructure('vous-connexion@test.fr');

        $this->client->request('GET', '/login');
        $loginToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');
        $this->client->request('POST', '/login', [
            'email'       => 'vous-connexion@test.fr',
            'password'    => self::PASSWORD,
            '_csrf_token' => $loginToken,
        ]);
        $this->client->followRedirect();

        // Refus neutre (il s'affiche avant même la vérification du mot de passe).
        $this->assertSelectorTextContains('.auth-error', 'Cette adresse email n\'est pas encore confirmée.');

        $resendForm  = 'form[action="/verifier-email/renvoyer"]';
        $resendToken = $this->getCsrfTokenFromHtml($resendForm . ' input[name="_csrf_token"]');
        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => 'vous-connexion@test.fr',
            '_csrf_token' => $resendToken,
        ]);

        $email = $this->sentEmail();
        self::assertSame(self::SUBJECT_VOUS, $email->getSubject());
        $this->assertEmailTextBodyContains($email, 'Vous n\'avez pas créé de compte sur Bazaart ?');
        $this->assertResponseRedirects('/verifier-email/confirmation');
    }

    /**
     * Inscription « Structure » avec des majuscules, puis connexion et renvoi en
     * minuscules dans le même navigateur. Depuis ADR-0045, c'est la même adresse :
     * le compte est retrouvé, l'email part à l'adresse enregistrée, et la réponse
     * garde le « vous » de l'inscription au lieu de passer au neutre.
     */
    public function testRenvoiAvecDAutresMajusculesGardeLeVous(): void
    {
        $this->register('Vous-Casse@Test.fr', 'organisation');
        $this->client->followRedirect();

        $this->client->request('GET', '/login');
        $loginToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');
        $this->client->request('POST', '/login', [
            'email'       => 'vous-casse@test.fr',
            'password'    => self::PASSWORD,
            '_csrf_token' => $loginToken,
        ]);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.auth-error', 'Cette adresse email n\'est pas encore confirmée.');

        $resendForm  = 'form[action="/verifier-email/renvoyer"]';
        $resendToken = $this->getCsrfTokenFromHtml($resendForm . ' input[name="_csrf_token"]');
        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => 'vous-casse@test.fr',
            '_csrf_token' => $resendToken,
        ]);

        $email = $this->sentEmail();
        self::assertSame(self::SUBJECT_VOUS, $email->getSubject());
        $this->assertEmailAddressContains($email, 'to', 'Vous-Casse@Test.fr');

        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.auth-flash-success', 'Pensez à regarder dans vos spams.');
        $this->assertSelectorTextSame('h1.auth-title', 'Vérifiez votre boîte mail');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Rien ne trahit le type d'un compte
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Le refus de connexion d'un compte non confirmé s'affiche à quiconque tape
     * l'adresse : il doit être le même pour un artiste et pour une structure.
     */
    public function testRefusDeConnexionIdentiquePourUnArtisteEtUneStructure(): void
    {
        $this->createTestUser('tu-refus@test.fr', self::PASSWORD, ['ROLE_ARTIST'], verified: false);
        $this->createUnverifiedStructure('vous-refus@test.fr');

        $pages = [];
        foreach (['tu-refus@test.fr', 'vous-refus@test.fr'] as $address) {
            $this->client->restart();
            $this->client->request('GET', '/login');
            $loginToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');
            $this->client->request('POST', '/login', [
                'email'       => $address,
                'password'    => self::PASSWORD,
                '_csrf_token' => $loginToken,
            ]);
            $this->client->followRedirect();

            $this->assertSelectorExists('form[action="/verifier-email/renvoyer"]');
            $pageText        = $this->client->getCrawler()->filter('.auth-error')->text();
            $pages[$address] = str_replace($address, '<adresse>', $pageText);
        }

        self::assertCount(1, array_unique($pages), 'Le refus ne doit pas dépendre du type de compte.');
    }

    /**
     * Vrai lien expiré : il ne prouve plus qui l'ouvre. Dans le navigateur de
     * l'inscription, la page garde le « vous » ; dans un autre navigateur, elle montre
     * l'adresse (le lien a été envoyé à cette boîte) mais reste neutre : elle ne révèle
     * pas que le compte est une structure.
     *
     * Jusqu'au 28/12/2026, ce test utilisait un lien trafiqué, qui gardait lui aussi
     * l'adresse du compte : c'était la faille (voir le test suivant et
     * EmailVerificationLinkTest). Le lien est maintenant un vrai lien expiré
     * (AbstractE2ETestCase::expiredVerifyUrl()).
     */
    public function testLienExpireAfficheUnePageNeutreDansUnAutreNavigateur(): void
    {
        $this->register('vous-lien@test.fr', 'organisation');
        $expiredLink = $this->expiredVerifyUrl($this->registeredUser('vous-lien@test.fr'));

        // Même navigateur que l'inscription : toujours « vous ».
        $this->client->request('GET', $expiredLink);
        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.auth-flash-error', 'Le lien de confirmation est invalide ou a expiré.');
        $this->assertSelectorTextSame('h1.auth-title', 'Vérifiez votre boîte mail');

        // Autre navigateur : l'adresse du lien, en formulation neutre, ni « vous » ni « tu ».
        $this->client->restart();
        $this->client->request('GET', $expiredLink);
        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->client->followRedirect();
        $this->assertPageTitleSame('Confirmation de l\'adresse email — Bazaart');
        $this->assertSelectorTextSame('h1.auth-title', 'Confirmation de l\'adresse email');
        $this->assertSelectorTextContains('.auth-email-highlight', 'vous-lien@test.fr');
        $this->assertSelectorTextContains('.auth-hint', 'Email pas reçu ?');
        $this->assertSelectorTextContains('.auth-flash-error', 'Un nouveau lien peut être demandé avec le bouton ci-dessous.');
        $this->assertSelectorTextNotContains('.auth-form-wrapper', 'Vérifiez');
        $this->assertSelectorTextNotContains('.auth-form-wrapper', 'Vérifie ta');
        // Le bouton « Renvoyer » envoie quand même l'email, en « vous » : il suit le compte.
        $csrfToken = $this->getCsrfTokenFromHtml('form[action="/verifier-email/renvoyer"] input[name="_csrf_token"]');
        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => 'vous-lien@test.fr',
            '_csrf_token' => $csrfToken,
        ]);
        self::assertSame(self::SUBJECT_VOUS, $this->sentEmail()->getSubject());
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.auth-flash-success', 'L\'email peut arriver dans le dossier des spams.');
    }

    /**
     * Lien trafiqué : il ne met jamais l'adresse d'un compte en session (faille
     * corrigée le 28/12/2026, EmailVerificationLinkTest). Dans le navigateur de
     * l'inscription, la page garde seulement ce qu'elle savait déjà : l'adresse et le
     * « vous » de CETTE inscription, même quand le lien vise un autre compte. Dans un
     * autre navigateur, le propre lien de la structure, abîmé, donne le champ vide, en
     * formulation neutre : la page ne révèle ni l'adresse ni le type du compte.
     */
    public function testLienTrafiqueNeMontreQueCeQueSaitDejaLeNavigateur(): void
    {
        $other = $this->createUnverifiedStructure('vous-autre@test.fr');
        $this->register('vous-trafique@test.fr', 'organisation');
        $badLink = $this->lastVerifyUrl() . 'x'; // jeton modifié : signature refusée

        // Navigateur de l'inscription, lien abîmé de son propre compte : page inchangée.
        $this->client->request('GET', $badLink);
        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.auth-flash-error', 'Le lien de confirmation est invalide ou a expiré.');
        $this->assertSelectorTextSame('h1.auth-title', 'Vérifiez votre boîte mail');
        $this->assertSelectorTextContains('.auth-email-highlight', 'vous-trafique@test.fr');

        // Même navigateur, numéro d'un autre compte : rien de cet autre compte. Avant la
        // correction, la page passait au neutre et affichait vous-autre@test.fr.
        $this->client->request('GET', '/verifier-email?id=' . $other->getId());
        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->client->followRedirect();
        $this->assertSelectorTextSame('h1.auth-title', 'Vérifiez votre boîte mail');
        $this->assertSelectorTextContains('.auth-email-highlight', 'vous-trafique@test.fr');
        self::assertStringNotContainsString('vous-autre@test.fr', (string) $this->client->getResponse()->getContent());

        // Autre navigateur, lien abîmé : champ vide, formulation neutre, aucune adresse.
        $this->client->restart();
        $this->client->request('GET', $badLink);
        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->client->followRedirect();
        $this->assertPageTitleSame('Recevoir un nouveau lien — Bazaart');
        $this->assertSelectorTextSame('h1.auth-title', 'Recevoir un nouveau lien');
        $this->assertSelectorNotExists('.auth-email-highlight');
        $this->assertSelectorExists('form[action="/verifier-email/renvoyer"] input[type="email"][name="email"]');
        $this->assertSelectorTextContains('.auth-flash-error', 'Le lien de confirmation est invalide ou a expiré.');
        $this->assertSelectorTextNotContains('.auth-form-wrapper', 'Vérifiez');
        self::assertStringNotContainsString('vous-trafique@test.fr', (string) $this->client->getResponse()->getContent());
    }

    // ─── Fabriques et lectures ──────────────────────────────────────────────

    /**
     * Inscription par le formulaire /register (jeton CSRF lu dans le HTML), avec le
     * choix 'organisation' (« Structure ») ou 'artiste'. La redirection n'est pas suivie.
     */
    private function register(string $address, string $profileType): void
    {
        $this->client->request('GET', '/register?profil=' . $profileType);
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/register', [
            'first_name'       => 'Awa',
            'last_name'        => 'Test',
            'email'            => $address,
            'password'         => self::PASSWORD,
            'confirm_password' => self::PASSWORD,
            'profile_type'     => $profileType,
            '_csrf_token'      => $csrfToken,
        ]);
    }

    /** Compte créé par register(), relu en base (les requêtes ont vidé l'EntityManager du test). */
    private function registeredUser(string $address): User
    {
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $address]);
        self::assertInstanceOf(User::class, $user, sprintf('Le compte %s doit exister.', $address));

        return $user;
    }

    /** Compte inscrit comme « Structure » (demande à envoyer) qui n'a pas confirmé son adresse. */
    private function createUnverifiedStructure(string $address): User
    {
        $user = $this->createPendingOrganisationUser($address);
        $user->setIsVerified(false);
        $this->em->flush();

        return $user;
    }

    /**
     * Le seul email réellement envoyé par la dernière requête.
     *
     * Le mailer passe par Messenger (transport synchrone) : Symfony journalise d'abord
     * une copie « mise en file », puis l'email envoyé. On lit le second, comme
     * StructureAdminDecisionTest::sentEmail().
     */
    private function sentEmail(): TemplatedEmail
    {
        self::assertEmailCount(1);
        $sent = array_values(array_filter(
            self::getMailerEvents(),
            static fn ($event): bool => !$event->isQueued(),
        ));
        $email = $sent[0]->getMessage();
        self::assertInstanceOf(TemplatedEmail::class, $email);

        return $email;
    }

    /**
     * Lien de confirmation du dernier email, lu dans sa version texte (le contexte d'un
     * TemplatedEmail est vidé une fois l'email rendu). À appeler juste après l'envoi.
     */
    private function lastVerifyUrl(): string
    {
        self::assertSame(
            1,
            preg_match('#https?://\S+/verifier-email\?\S+#', (string) $this->sentEmail()->getTextBody(), $matches),
            'La version texte de l\'email doit contenir le lien de confirmation.',
        );

        return $matches[0];
    }

    /** Aucune tournure en « tu » dans les deux versions de l'email d'une structure. */
    private function assertNoTutoiement(TemplatedEmail $email): void
    {
        foreach (['ton compte', 'ton adresse', 'Tu n\'as pas', 'tu pourras', 'Ignore simplement', 'Tu reçois', 'copie-colle '] as $sentence) {
            $this->assertEmailTextBodyNotContains($email, $sentence);
            $this->assertEmailHtmlBodyNotContains($email, $sentence);
        }
    }
}
