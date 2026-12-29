<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\User;
use App\Service\PendingVerificationSessionService;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Mime\Email;

/**
 * EmailVerificationLinkTest — clic sur un lien de confirmation refusé : la page de
 * confirmation ne montre l'adresse d'un compte qu'à qui a reçu son vrai lien.
 *
 * La faille corrigée (28/12/2026, complément d'ADR-0043) :
 *   /verifier-email?id=<numéro>&… avec une fausse signature, pour un compte pas
 *   encore confirmé, mettait l'adresse de ce compte en session (clé
 *   pending_verification_email), et /verifier-email/confirmation l'affichait. Les
 *   numéros des comptes se suivent : n'importe qui pouvait lire, un par un, l'adresse
 *   de chaque compte pas encore confirmé. Contraire à la règle de Gaëlle (l'adresse
 *   d'un membre n'est jamais montrée à un autre membre) et au RGPD.
 *
 * Ce qui décide (EmailVerificationService::isGenuineExpiredLink()) : seul un VRAI lien
 * expiré (signature valable, jeton de l'adresse actuelle du compte, seulement trop
 * vieux) garde l'adresse en session. Le bundle contrôle la signature, puis la date,
 * puis le jeton : un lien expiré envoyé à une ancienne adresse passe le contrôle de
 * la date avant celui du jeton, d'où le scénario 3.
 *
 * Scénarios (chaque fois dans un navigateur neuf, sans inscription : celui de
 * quelqu'un qui essaie des numéros) :
 *   1. Lien trafiqué (sans signature, signature inventée, vrai lien d'un autre compte
 *      dont on a changé le numéro) : ni la page ni la session ne contiennent l'adresse ;
 *      la page montre le champ vide, en formulation neutre.
 *   2. Vrai lien expiré : comportement gardé, l'adresse est affichée avec le bouton
 *      « Renvoyer », qui envoie un nouveau lien.
 *   3. Vrai lien expiré, mais l'adresse du compte a changé depuis l'envoi : rien en session.
 *   4. Lien encore valable, adresse changée depuis l'envoi : rien en session.
 *   5. Identifiant inconnu : retour à l'inscription, comme avant.
 *   6. Compte déjà confirmé : retour à la connexion, comme avant.
 *
 * Le navigateur de l'inscription (pronom, adresse de CETTE inscription) est vérifié
 * dans StructureEmailConfirmationTest.
 *
 * Conventions des E2E : redirections non suivies, jetons CSRF lus dans le HTML,
 * « navigateur neuf » = $this->client->restart(). La session se lit juste après la
 * requête du clic, avant de suivre la redirection (StructureSignupTest::session()).
 */
class EmailVerificationLinkTest extends AbstractE2ETestCase
{
    private const string PASSWORD = 'TestPass12!';

    /** Message d'un lien refusé, le même dans tous les cas (AuthController::verifyEmail()). */
    private const string REFUSED_LINK_MESSAGE = 'Le lien de confirmation est invalide ou a expiré.';

    protected function setUp(): void
    {
        parent::setUp();

        // Base vidée avant chaque test : chaque test crée ses comptes (users.email est UNIQUE).
        $this->purgeDatabase();
    }

    // ─── 1. Lien trafiqué ────────────────────────────────────────────────────

    /**
     * L'attaque décrite dans docs/a-voir-ensuite.md : un numéro de compte, une
     * signature fausse. Quatre façons de l'écrire, du lien le plus court au vrai lien
     * d'un autre compte (celui de la personne curieuse, reçu dans sa propre boîte)
     * dont elle a changé le numéro.
     */
    public function testLienTrafiqueNeMontrePasLAdresseDuCompte(): void
    {
        $victim  = $this->createTestUser('lien-victime@test.fr', self::PASSWORD, ['ROLE_ARTIST'], verified: false);
        $curious = $this->createTestUser('lien-curieux@test.fr', self::PASSWORD, ['ROLE_ARTIST'], verified: false);
        $victimId = (string) $victim->getId();

        $links = [
            'sans signature'                  => '/verifier-email?id=' . $victimId,
            'signature inventée'              => '/verifier-email?expires=' . (time() + 3600) . '&id=' . $victimId . '&signature=inventee&token=invente',
            'signature inventée, date passée' => '/verifier-email?expires=1&id=' . $victimId . '&signature=inventee&token=invente',
            'vrai lien, numéro changé'        => (string) preg_replace(
                '/([?&]id=)\d+/',
                '${1}' . $victimId,
                $this->expiredVerifyUrl($curious),
            ),
        ];

        foreach ($links as $label => $link) {
            $this->client->restart();
            $this->client->request('GET', $link);

            // Même page d'arrivée qu'avant (proposer un nouveau lien), aucun email…
            $this->assertResponseRedirects('/verifier-email/confirmation', null, $label);
            self::assertEmailCount(0, null, $label);

            // … mais rien du compte en session : ni l'adresse, ni le choix d'inscription.
            $this->assertSessionHoldsNothingOf('lien-victime@test.fr', $label);
            self::assertFalse(
                $this->session()->has(PendingVerificationSessionService::PROFILE_KEY),
                $label . ' : aucun choix d\'inscription en session.',
            );

            // La page : champ vide, formulation neutre, et l'adresse nulle part.
            $this->client->followRedirect();
            $this->assertResponseIsSuccessful();
            $this->assertEmptyFieldPage($label);
            $this->assertPageDoesNotContain('lien-victime@test.fr', $label);
            $this->assertSelectorTextContains('.auth-flash-error', self::REFUSED_LINK_MESSAGE);
        }

        // Le lien refusé n'a rien confirmé.
        self::assertFalse($this->reloadUser($victim)->isVerified(), 'Un lien trafiqué ne confirme pas le compte.');
    }

    // ─── 2. Vrai lien expiré ─────────────────────────────────────────────────

    /**
     * Comportement gardé : le lien a été envoyé à cette adresse, la personne qui le
     * tient l'a reçu. La page l'affiche avec le bouton « Renvoyer », qui envoie un
     * nouveau lien. Navigateur neuf : page neutre (rien ne dit qui la lit).
     */
    public function testVraiLienExpireMontreLAdresseEtLeBoutonDeRenvoi(): void
    {
        $user = $this->createTestUser('lien-expire@test.fr', self::PASSWORD, ['ROLE_ARTIST'], verified: false);

        $this->client->request('GET', $this->expiredVerifyUrl($user));
        $this->assertResponseRedirects('/verifier-email/confirmation');
        self::assertSame(
            'lien-expire@test.fr',
            $this->session()->get(PendingVerificationSessionService::EMAIL_KEY),
            'Vrai lien expiré : l\'adresse est gardée pour le bouton « Renvoyer ».',
        );

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.auth-flash-error', self::REFUSED_LINK_MESSAGE);
        $this->assertSelectorTextContains('.auth-email-highlight', 'lien-expire@test.fr');
        $resendForm = 'form[action="/verifier-email/renvoyer"]';
        $this->assertSelectorExists($resendForm . ' input[type="hidden"][name="email"][value="lien-expire@test.fr"]');
        $this->assertSelectorTextContains($resendForm . ' button', 'Renvoyer l\'email de confirmation');
        // Navigateur sans inscription : ni « vous » ni « tu ».
        $this->assertSelectorTextSame('h1.auth-title', 'Confirmation de l\'adresse email');

        // Le bouton envoie un nouveau lien à cette adresse.
        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => 'lien-expire@test.fr',
            '_csrf_token' => $this->getCsrfTokenFromHtml($resendForm . ' input[name="_csrf_token"]'),
        ]);
        self::assertEmailCount(1);
        $email = $this->getMailerMessage();
        self::assertNotNull($email);
        $this->assertEmailAddressContains($email, 'to', 'lien-expire@test.fr');
        $this->assertResponseRedirects('/verifier-email/confirmation');

        self::assertFalse($this->reloadUser($user)->isVerified(), 'Un lien expiré ne confirme pas le compte.');
    }

    // ─── 3. Vrai lien expiré, adresse changée depuis l'envoi ─────────────────

    /**
     * Le lien a été envoyé à l'ANCIENNE adresse. Le bundle contrôle la date avant le
     * jeton de l'adresse : il lève l'exception « expiré », comme pour un lien ordinaire.
     * La nouvelle adresse ne doit pas apparaître pour autant (anonymisation à la
     * suppression du compte, ou toute autre modification future de l'adresse).
     */
    public function testVraiLienExpireEnvoyeAUneAncienneAdresseNeMontreRien(): void
    {
        $user = $this->createTestUser('lien-ancienne@test.fr', self::PASSWORD, ['ROLE_ARTIST'], verified: false);
        $link = $this->expiredVerifyUrl($user);

        $user->setEmail('lien-nouvelle@test.fr');
        $this->em->flush();

        $this->client->request('GET', $link);
        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->assertSessionHoldsNothingOf('lien-nouvelle@test.fr');
        $this->assertSessionHoldsNothingOf('lien-ancienne@test.fr');

        $this->client->followRedirect();
        $this->assertEmptyFieldPage();
        $this->assertPageDoesNotContain('lien-nouvelle@test.fr');
        $this->assertPageDoesNotContain('lien-ancienne@test.fr');
    }

    // ─── 4. Lien encore valable, adresse changée depuis l'envoi ──────────────

    /** WrongEmailVerifyException : lien de la plateforme, mais pour une autre adresse. */
    public function testLienValableEnvoyeAUneAncienneAdresseNeMontreRien(): void
    {
        $user = $this->createTestUser('lien-avant@test.fr', self::PASSWORD, ['ROLE_ARTIST'], verified: false);
        $link = $this->linkSentTo('lien-avant@test.fr');

        // Les requêtes ont vidé l'EntityManager du test : on relit le compte avant de
        // changer son adresse.
        $managed = $this->reloadUser($user);
        $managed->setEmail('lien-apres@test.fr');
        $this->em->flush();

        $this->client->restart();
        $this->client->request('GET', $link);
        $this->assertResponseRedirects('/verifier-email/confirmation');
        $this->assertSessionHoldsNothingOf('lien-apres@test.fr');
        $this->assertSessionHoldsNothingOf('lien-avant@test.fr');

        $this->client->followRedirect();
        $this->assertEmptyFieldPage();
        $this->assertPageDoesNotContain('lien-apres@test.fr');

        self::assertFalse($this->reloadUser($user)->isVerified(), 'Le lien d\'une ancienne adresse ne confirme pas le compte.');
    }

    // ─── 5. Identifiant inconnu : inchangé ───────────────────────────────────

    /** Compte supprimé entre l'envoi et le clic, ou numéro qui n'existe pas. */
    public function testIdentifiantInconnuRenvoieToujoursVersLInscription(): void
    {
        $user   = $this->createTestUser('lien-supprime@test.fr', self::PASSWORD, ['ROLE_ARTIST'], verified: false);
        $userId = (string) $user->getId();
        $link   = $this->expiredVerifyUrl($user);
        $this->em->remove($user);
        $this->em->flush();

        foreach (['vrai lien expiré' => $link, 'sans signature' => '/verifier-email?id=' . $userId] as $label => $url) {
            $this->client->restart();
            $this->client->request('GET', $url);

            $this->assertResponseRedirects('/register', null, $label);
            $this->assertSessionHoldsNothingOf('lien-supprime@test.fr', $label);

            $this->client->followRedirect();
            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains(
                '.auth-flash-error',
                'Ce compte n\'existe plus. Une nouvelle inscription est possible ci-dessous.',
            );
        }
    }

    // ─── 6. Compte déjà confirmé : inchangé ──────────────────────────────────

    /** Lien refusé pour un compte confirmé : page de connexion, sans connecter personne. */
    public function testCompteDejaConfirmeRenvoieToujoursVersLaConnexion(): void
    {
        $user   = $this->createTestUser('lien-confirme@test.fr', self::PASSWORD, ['ROLE_ARTIST'], verified: true);
        $userId = (string) $user->getId();

        $links = [
            'sans signature'     => '/verifier-email?id=' . $userId,
            'signature inventée' => '/verifier-email?expires=' . (time() + 3600) . '&id=' . $userId . '&signature=inventee&token=invente',
            'vrai lien expiré'   => $this->expiredVerifyUrl($user),
        ];

        foreach ($links as $label => $link) {
            $this->client->restart();
            $this->client->request('GET', $link);

            $this->assertResponseRedirects('/login', null, $label);
            $this->assertSessionHoldsNothingOf('lien-confirme@test.fr', $label);

            // /login s'affiche (une personne connectée y serait redirigée ailleurs).
            $this->client->followRedirect();
            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains(
                '.auth-flash-info',
                'Ce compte est déjà confirmé. Il ne reste plus qu\'à se connecter.',
            );
            $this->assertPageDoesNotContain('lien-confirme@test.fr', $label);
        }
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /**
     * Session du navigateur de test, telle que la dernière requête l'a enregistrée.
     * Lire la session ne modifie rien (même lecture que StructureSignupTest::session()).
     */
    private function session(): SessionInterface
    {
        return $this->client->getRequest()->getSession();
    }

    /**
     * Rien de cette adresse dans la session : ni sous la clé de l'adresse en attente,
     * ni sous une autre clé, ni dans les messages flash pas encore affichés.
     */
    private function assertSessionHoldsNothingOf(string $address, string $label = ''): void
    {
        $session = $this->session();
        $prefix  = $label === '' ? '' : $label . ' : ';

        self::assertNull(
            $session->get(PendingVerificationSessionService::EMAIL_KEY),
            $prefix . 'aucune adresse en attente de confirmation en session.',
        );

        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        self::assertStringNotContainsString(
            $address,
            serialize([$session->all(), $session->getFlashBag()->peekAll()]),
            $prefix . 'l\'adresse ne doit être nulle part dans la session.',
        );
    }

    /** État « adresse inconnue » de la page de confirmation, en formulation neutre. */
    private function assertEmptyFieldPage(string $label = ''): void
    {
        $resendForm = 'form[action="/verifier-email/renvoyer"]';

        $this->assertSelectorExists($resendForm . ' input[type="email"][name="email"]');
        $this->assertSelectorNotExists($resendForm . ' input[type="hidden"][name="email"]');
        $this->assertSelectorNotExists('.auth-email-highlight');
        $this->assertPageTitleSame('Recevoir un nouveau lien — Bazaart', $label);
        $this->assertSelectorTextSame('h1.auth-title', 'Recevoir un nouveau lien');
        $this->assertSelectorTextNotContains('.auth-form-wrapper', 'Vérifiez');
        $this->assertSelectorTextNotContains('.auth-form-wrapper', 'Vérifie ta');
    }

    /** L'adresse n'apparaît nulle part dans la réponse (texte, champs, attributs). */
    private function assertPageDoesNotContain(string $address, string $label = ''): void
    {
        self::assertStringNotContainsString(
            $address,
            (string) $this->client->getResponse()->getContent(),
            ($label === '' ? '' : $label . ' : ') . 'la page ne doit pas montrer l\'adresse ' . $address . '.',
        );
    }

    /**
     * Lien de confirmation envoyé à cette adresse par le bouton de renvoi (page de
     * confirmation sans session), lu dans la version texte de l'email : même lecture
     * que lastVerifyUrl() de StructureEmailConfirmationTest et StructureSignupTest.
     */
    private function linkSentTo(string $address): string
    {
        $this->client->request('GET', '/verifier-email/confirmation');
        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => $address,
            '_csrf_token' => $this->getCsrfTokenFromHtml('input[name="_csrf_token"]'),
        ]);

        self::assertEmailCount(1);
        $email = $this->getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame(
            1,
            preg_match('#https?://\S+/verifier-email\?\S+#', (string) $email->getTextBody(), $matches),
            'La version texte de l\'email doit contenir le lien de confirmation.',
        );

        return $matches[0];
    }

    /** Compte relu en base (les requêtes ont vidé l'EntityManager du test). */
    private function reloadUser(User $user): User
    {
        $this->em->clear();
        $reloaded = $this->em->find(User::class, $user->getId());
        self::assertNotNull($reloaded, sprintf('Le compte %s doit exister.', $user->getEmail()));

        return $reloaded;
    }
}
