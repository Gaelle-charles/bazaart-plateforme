<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\User;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * SecretUrlPagesTest : une page dont l'adresse contient un code secret ne transmet
 * cette adresse à personne.
 *
 * LE DÉFAUT CORRIGÉ (30/12/2026) :
 *   Pour qui a accepté la mesure d'audience, base.html.twig charge Google Analytics,
 *   qui envoie à Google l'adresse complète de chaque page. Celle du lien « mot de passe
 *   oublié » contient un code qui permet de changer le mot de passe pendant une heure.
 *
 * LA RÈGLE (secret_in_url, dans base.html.twig) :
 *   Le gabarit d'une telle page écrit {% set secret_in_url = true %}. Google Analytics
 *   n'y est jamais chargé, et le navigateur ne donne pas l'adresse à la page suivante,
 *   où Google la lirait comme page de provenance.
 *
 * SCÉNARIOS :
 *   1. Lien « mot de passe oublié » : la page, un mot de passe refusé, un lien expiré
 *   2. Lien de confirmation de l'adresse ouvert dans un autre navigateur que celui de
 *      l'inscription : la page du mot de passe, puis un mot de passe refusé
 *   3. Les autres pages restent mesurées après « Accepter », dont celles qui suivent
 *      ces liens (connexion, nouvelle demande)
 *
 * PHPUnit n'exécute pas le JavaScript : ces tests cherchent dans la page ce qui peut
 * charger le script de Google.
 */
final class SecretUrlPagesTest extends AbstractE2ETestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();
    }

    public function testLienMotDePasseOublie_AdresseTransmiseAPersonne(): void
    {
        // Même lien que celui de l'email : le code en clair dans l'adresse, son
        // empreinte en base (PasswordResetService).
        $code = bin2hex(random_bytes(32));
        $user = $this->createRegularUser('oubli@test.fr');
        $user->setResetTokenHash(hash('sha256', $code));
        $user->setResetTokenExpiresAt(new \DateTime('+1 hour'));
        $this->em->flush();
        $link = '/reinitialiser-mot-de-passe/' . $code;

        $this->client->request('GET', $link);
        $this->assertSelectorExists('input[name="confirm_password"]');
        $this->assertAddressStaysPrivate('formulaire');

        // Mot de passe trop faible : la même page revient, à la même adresse.
        $this->client->request('POST', $link, [
            'password'         => 'court',
            'confirm_password' => 'court',
            '_csrf_token'      => $this->getCsrfTokenFromHtml('input[name="_csrf_token"]'),
        ]);
        $this->assertSelectorTextContains('.auth-error', 'au moins 10 caractères');
        $this->assertAddressStaysPrivate('mot de passe refusé');

        $this->client->request('GET', '/reinitialiser-mot-de-passe/' . bin2hex(random_bytes(32)));
        $this->assertSelectorTextContains('.auth-token-error', 'Ce lien n\'est plus valide.');
        $this->assertAddressStaysPrivate('lien expiré');
    }

    public function testLienDeConfirmation_AdresseTransmiseAPersonne(): void
    {
        $user = $this->createTestUser('nouveau@test.fr', 'TestPass12!', ['ROLE_ARTIST'], verified: false);

        $this->client->request('GET', $this->confirmationLink($user));
        $this->assertSelectorExists('#verify-email-password-form');
        $this->assertAddressStaysPrivate('page du mot de passe');

        $form = $this->client->getCrawler()->filter('#verify-email-password-form')->form(['password' => 'Autre12345!']);
        $this->client->submit($form);
        $this->assertSelectorTextContains('.auth-error', 'Ce mot de passe ne correspond pas');
        $this->assertAddressStaysPrivate('mot de passe refusé');
    }

    public function testLesAutresPages_RestentMesurees(): void
    {
        foreach (['/', '/tarifs', '/login', '/mot-de-passe-oublie'] as $path) {
            $this->client->request('GET', $path);
            $this->assertPageIsMeasured($path);
        }

        // Espace membre : gabarits différents, même base.html.twig.
        $this->loginAs($this->createArtistUser());
        $this->client->request('GET', '/profil/rgpd');
        $this->assertPageIsMeasured('/profil/rgpd');
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /** Rien dans la page ne peut charger Google Analytics, et l'adresse n'est pas transmise. */
    private function assertAddressStaysPrivate(string $label): void
    {
        $this->assertResponseIsSuccessful($label);
        $html = (string) $this->client->getResponse()->getContent();

        // str_contains() : en cas d'échec, le message ne recopie pas toute la page.
        self::assertFalse(str_contains($html, 'googletagmanager.com'), $label . ' : la page peut charger Google Analytics.');
        self::assertFalse(str_contains($html, 'window._bzrtLoadGA = '), $label . ' : « Accepter » chargerait Google Analytics.');
        $this->assertSelectorExists('head meta[name="referrer"][content="no-referrer"]', $label);

        // Le bandeau marche quand même : « Refuser » arrête la mesure et efface ses cookies.
        $this->assertSelectorExists('#cookie-banner #cookie-refuse', $label);
        self::assertTrue(str_contains($html, 'window._bzrtStopGA = stopGA'), $label . ' : « Refuser » n\'arrête plus la mesure.');
    }

    /** Google Analytics peut être chargé après « Accepter », et la page de provenance est connue. */
    private function assertPageIsMeasured(string $label): void
    {
        $this->assertResponseIsSuccessful($label);
        $html = (string) $this->client->getResponse()->getContent();

        self::assertTrue(str_contains($html, 'https://www.googletagmanager.com/gtag/js?id='), $label . ' : la page n\'est plus mesurée.');
        self::assertTrue(str_contains($html, 'window._bzrtLoadGA = loadGA'), $label . ' : « Accepter » ne charge plus rien.');
        $this->assertSelectorNotExists('meta[name="referrer"]', $label);
    }

    /** Lien de confirmation valable, comme EmailVerificationService::sendVerificationEmail(). */
    private function confirmationLink(User $user): string
    {
        $helper = static::getContainer()->get(VerifyEmailHelperInterface::class);
        self::assertInstanceOf(VerifyEmailHelperInterface::class, $helper);

        return $helper->generateSignature(
            'app_verify_email',
            (string) $user->getId(),
            $user->getEmail(),
            ['id' => (string) $user->getId()],
        )->getSignedUrl();
    }
}
