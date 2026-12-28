<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use Symfony\Bridge\Twig\Mime\TemplatedEmail;

/**
 * EmailVerificationResendTest — redemander son lien de confirmation, même sans session.
 *
 * Le parcours bloquant corrigé :
 *   1. Le lien de confirmation reçu à l'inscription expire.
 *   2. La personne tente de se connecter : refus, « va sur /verifier-email/confirmation ».
 *   3. Cette page redirigeait vers /register quand la session ne contenait pas l'adresse
 *      (autre appareil, session expirée)…
 *   4. … où l'adresse est « déjà utilisée ». Impossible de confirmer son compte sans
 *      l'aide de l'équipe.
 *
 * Scénarios testés :
 *   1. Sans session, la page de confirmation affiche un champ email (plus de redirection).
 *   2. Saisir l'adresse d'un compte non confirmé envoie un nouveau lien à cette adresse.
 *   3. La réponse est la même pour un compte non confirmé, un compte déjà confirmé et une
 *      adresse inconnue (anti-énumération), que le compte soit artiste ou structure
 *      (« vous » pour les structures, ADR-0044) ; seul un compte non confirmé reçoit un
 *      email.
 *   4. Un token CSRF invalide ramène sur la page de confirmation, plus sur /register.
 *   5. Sur /login, le refus d'un compte non confirmé propose un bouton de renvoi,
 *      pré-rempli avec l'adresse saisie, qui envoie bien un nouveau lien.
 *   6. Un refus ordinaire (mauvais mot de passe) ne propose pas ce bouton.
 *   7. Le lien envoyé est valable 24 heures, et l'email comme la page le disent.
 *
 * Note sur les emails : en test, MAILER_DSN=null://null n'envoie rien, mais Symfony
 * garde la trace des emails de la DERNIÈRE requête : assertEmailCount() doit donc être
 * appelé juste après le POST, avant de suivre la redirection.
 */
class EmailVerificationResendTest extends AbstractE2ETestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Base propre : chaque test crée ses comptes, et users.email est UNIQUE.
        $this->purgeDatabase();
    }

    // ─── Test 1 : page de confirmation sans session ──────────────────────────

    /**
     * Un client neuf (créé dans setUp) a une session vide : c'est la situation
     * d'une personne qui arrive d'un autre appareil, ou dont la session a expiré.
     */
    public function testConfirmationPageWithoutSessionShowsEmailField(): void
    {
        $this->client->request('GET', '/verifier-email/confirmation');

        // Avant la correction : redirection 302 vers /register.
        $this->assertResponseIsSuccessful();

        // Un vrai champ de saisie (et non le champ caché de l'état « adresse connue »),
        // dans le formulaire qui envoie vers la route de renvoi, avec son token CSRF.
        $this->assertSelectorExists('form[action="/verifier-email/renvoyer"] input[type="email"][name="email"]');
        $this->assertSelectorExists('form[action="/verifier-email/renvoyer"] input[name="_csrf_token"]');
    }

    // ─── Test 2 : renvoi depuis le champ email ───────────────────────────────

    public function testResendFromEmailFieldSendsNewLink(): void
    {
        $this->createTestUser(
            email:    'en.attente@test.fr',
            password: 'TestPass12!',
            verified: false,
        );

        // Charge la page (session vide → champ email) pour récupérer le token CSRF.
        $this->client->request('GET', '/verifier-email/confirmation');
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => 'en.attente@test.fr',
            '_csrf_token' => $csrfToken,
        ]);

        // Un email de confirmation est parti, vers la bonne adresse.
        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailAddressContains($email, 'to', 'en.attente@test.fr');

        // Retour sur la page de confirmation, avec le message qui reprend l'adresse.
        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.auth-flash-success', 'en.attente@test.fr');
    }

    // ─── Test 3 : même réponse, quel que soit le compte ──────────────────────

    /**
     * Le formulaire est public : n'importe qui peut y taper n'importe quelle adresse.
     * La réponse ne doit pas permettre de savoir si l'adresse a un compte, ni si ce
     * compte est confirmé, ni s'il s'agit d'un artiste ou d'une structure : seul
     * l'email envoyé parle en « vous » à une structure (ADR-0044), et seule la
     * personne qui le reçoit le voit.
     */
    public function testResendAnswersTheSameWhateverTheAccount(): void
    {
        $this->createTestUser(email: 'non.confirme@test.fr', password: 'TestPass12!', verified: false);
        $this->createTestUser(email: 'confirme@test.fr', password: 'TestPass12!', verified: true);
        $this->createTestUser(email: 'artiste.non.confirme@test.fr', password: 'TestPass12!', roles: ['ROLE_ARTIST'], verified: false);
        // Inscription « Structure » pas encore confirmée, et structure déjà confirmée.
        $this->createPendingOrganisationUser('structure.non.confirmee@test.fr')->setIsVerified(false);
        $this->em->flush();
        $this->createPendingOrganisationUser('structure.confirmee@test.fr');

        // Adresse → nombre d'emails attendus.
        $cases = [
            'non.confirme@test.fr'            => 1, // compte qui attend sa confirmation : on envoie
            'confirme@test.fr'                => 0, // compte déjà confirmé : rien à envoyer
            'inconnu@test.fr'                 => 0, // aucun compte : rien à envoyer
            'artiste.non.confirme@test.fr'    => 1, // artiste non confirmé : email en « tu »
            'structure.non.confirmee@test.fr' => 1, // structure non confirmée : email en « vous »
            'structure.confirmee@test.fr'     => 0, // structure déjà confirmée : rien à envoyer
        ];
        // Objet attendu de l'email envoyé : il suit le compte, pas la page.
        $subjects = [
            'non.confirme@test.fr'            => '[Bazaart] Confirme ton adresse email',
            'artiste.non.confirme@test.fr'    => '[Bazaart] Confirme ton adresse email',
            'structure.non.confirmee@test.fr' => '[Bazaart] Confirmez votre adresse email',
        ];

        $pages = [];
        foreach ($cases as $address => $expectedEmails) {
            $this->client->request('GET', '/verifier-email/confirmation');
            $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

            $this->client->request('POST', '/verifier-email/renvoyer', [
                'email'       => $address,
                '_csrf_token' => $csrfToken,
            ]);

            // Seul le compte non confirmé reçoit un email…
            $this->assertEmailCount($expectedEmails, null, 'Nombre d\'emails envoyés pour ' . $address);
            if ($expectedEmails === 1) {
                $email = $this->getMailerMessage();
                $this->assertInstanceOf(TemplatedEmail::class, $email);
                $this->assertSame($subjects[$address], $email->getSubject(), 'Objet de l\'email pour ' . $address);
            }

            // … mais la réponse ne le laisse pas deviner : même redirection…
            $this->assertResponseRedirects('/verifier-email/confirmation');

            // … et même page d'arrivée, une fois retirée l'adresse que la personne
            // vient de saisir (le message la reprend, pour repérer une faute de frappe).
            $this->client->followRedirect();
            $pageText        = $this->client->getCrawler()->filter('.auth-form-wrapper')->text();
            $pages[$address] = str_replace($address, '<adresse>', $pageText);
        }

        $this->assertCount(
            1,
            array_unique($pages),
            'La page affichée après un renvoi doit être identique pour toutes les adresses.'
        );
    }

    // ─── Test 4 : une erreur ramène sur la page de confirmation ─────────────

    public function testInvalidCsrfTokenBringsBackToConfirmationPage(): void
    {
        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => 'quelqu.un@test.fr',
            '_csrf_token' => 'jeton-invalide',
        ]);

        $this->assertEmailCount(0);

        // Avant : redirection vers /register, où l'adresse était « déjà utilisée ».
        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.auth-flash-error', 'Token de sécurité invalide');
    }

    // ─── Test 5 : bouton de renvoi sous le refus de connexion ────────────────

    /**
     * Flux attendu :
     *   POST /login (compte non confirmé) → refus (UserChecker, EmailNotVerifiedException)
     *   → la page /login affiche le refus ET un formulaire de renvoi pré-rempli
     *   → un clic sur le bouton envoie un nouveau lien à l'adresse saisie.
     */
    public function testLoginRefusalForUnverifiedAccountOffersResendButton(): void
    {
        $this->createTestUser(
            email:    'pas.encore@test.fr',
            password: 'TestPass12!',
            verified: false,
        );

        // Connexion avec le bon mot de passe : refusée, l'adresse n'est pas confirmée.
        $this->client->request('GET', '/login');
        $loginToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/login', [
            'email'       => 'pas.encore@test.fr',
            'password'    => 'TestPass12!',
            '_csrf_token' => $loginToken,
        ]);
        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();

        // Le refus, puis juste en dessous le formulaire de renvoi, avec l'adresse saisie.
        $this->assertSelectorTextContains('.auth-error', 'confirmée');
        $resendForm = 'form[action="/verifier-email/renvoyer"]';
        $this->assertSelectorExists($resendForm . ' input[type="hidden"][name="email"][value="pas.encore@test.fr"]');

        // Clic sur le bouton : on envoie le formulaire tel que la page l'a rendu.
        // (La page contient deux tokens CSRF : celui de la connexion et celui du
        // renvoi. On prend celui DU formulaire de renvoi.)
        $resendToken = $this->getCsrfTokenFromHtml($resendForm . ' input[name="_csrf_token"]');
        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => 'pas.encore@test.fr',
            '_csrf_token' => $resendToken,
        ]);

        // Un nouveau lien part vers cette adresse, puis retour sur la page de confirmation.
        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailAddressContains($email, 'to', 'pas.encore@test.fr');
        $this->assertResponseRedirects('/verifier-email/confirmation');
    }

    // ─── Test 6 : pas de bouton pour un refus ordinaire ──────────────────────

    public function testLoginRefusalForWrongPasswordOffersNoResendButton(): void
    {
        $this->createTestUser(
            email:    'deja.confirme@test.fr',
            password: 'TestPass12!',
            verified: true,
        );

        $this->client->request('GET', '/login');
        $loginToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        // Compte confirmé, mauvais mot de passe : refus « identifiants invalides ».
        $this->client->request('POST', '/login', [
            'email'       => 'deja.confirme@test.fr',
            'password'    => 'MauvaisMotDePasse1',
            '_csrf_token' => $loginToken,
        ]);
        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();

        // Le refus s'affiche, mais sans bouton de renvoi : il ne concerne que les
        // comptes dont l'adresse n'est pas encore confirmée.
        $this->assertSelectorExists('.auth-error');
        $this->assertSelectorNotExists('form[action="/verifier-email/renvoyer"]');
    }

    // ─── Test 7 : le lien est valable 24 heures ──────────────────────────────

    /**
     * lifetime: 86400 dans symfonycasts_verify_email.yaml (ADR-0043). La durée
     * affichée vient de EmailVerificationService::LINK_VALIDITY_LABEL.
     */
    public function testNewLinkIsValidFor24Hours(): void
    {
        $this->createTestUser(
            email:    'vingt.quatre@test.fr',
            password: 'TestPass12!',
            verified: false,
        );

        // La page annonce la durée de validité du lien.
        $this->client->request('GET', '/verifier-email/confirmation');
        $this->assertSelectorTextContains('.auth-hint', '24 heures');
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        // Horodatage AVANT l'envoi : le bundle calcule l'expiration à partir de
        // l'heure de création du lien, forcément postérieure.
        $before = time();
        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => 'vingt.quatre@test.fr',
            '_csrf_token' => $csrfToken,
        ]);

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertInstanceOf(TemplatedEmail::class, $email);

        // La date d'expiration est écrite dans le lien lui-même : paramètre « expires »
        // (horodatage Unix, couvert par la signature du lien).
        // On lit le lien dans la version texte de l'email, et non dans son contexte :
        // Symfony vide le contexte d'un TemplatedEmail dès qu'il est rendu
        // (TemplatedEmail::markAsRendered()). Le .txt.twig n'échappe pas les « & ».
        $this->assertSame(
            1,
            preg_match('#https?://\S+/verifier-email\?\S+#', (string) $email->getTextBody(), $matches),
            'Le lien de confirmation doit figurer dans la version texte de l\'email.'
        );
        parse_str((string) parse_url($matches[0], PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('expires', $query);
        $secondsValid = (int) $query['expires'] - $before;

        // 24 heures = 86 400 secondes, à quelques secondes près (durée du test).
        $this->assertGreaterThanOrEqual(86400, $secondsValid);
        $this->assertLessThan(86400 + 60, $secondsValid);

        // L'email annonce la même durée.
        $this->assertEmailHtmlBodyContains($email, '24 heures');
    }
}
