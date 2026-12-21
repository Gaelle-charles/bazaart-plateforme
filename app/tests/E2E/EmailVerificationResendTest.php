<?php

declare(strict_types=1);

namespace App\Tests\E2E;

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
 *      adresse inconnue (anti-énumération) ; seul le compte non confirmé reçoit un email.
 *   4. Un token CSRF invalide ramène sur la page de confirmation, plus sur /register.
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
     * compte est confirmé.
     */
    public function testResendAnswersTheSameWhateverTheAccount(): void
    {
        $this->createTestUser(email: 'non.confirme@test.fr', password: 'TestPass12!', verified: false);
        $this->createTestUser(email: 'confirme@test.fr', password: 'TestPass12!', verified: true);

        // Adresse → nombre d'emails attendus.
        $cases = [
            'non.confirme@test.fr' => 1, // compte qui attend sa confirmation : on envoie
            'confirme@test.fr'     => 0, // compte déjà confirmé : rien à envoyer
            'inconnu@test.fr'      => 0, // aucun compte : rien à envoyer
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
}
