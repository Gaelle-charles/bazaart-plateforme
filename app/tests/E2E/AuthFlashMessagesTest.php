<?php

declare(strict_types=1);

namespace App\Tests\E2E;

/**
 * AuthFlashMessagesTest — les pages /login et /register affichent les messages flash.
 *
 * Contexte :
 *   Plusieurs contrôleurs laissent un message avec addFlash() puis redirigent vers
 *   /login ou /register (motif POST → redirection → GET). La page de connexion
 *   n'affichait aucun message flash, et la page d'inscription seulement les succès :
 *   les autres restaient en session et ressortaient plus tard, hors contexte, sur
 *   une autre page. Le partial auth/_flash_messages.html.twig les affiche désormais.
 *
 * Scénarios testés :
 *   1. /login affiche un message « info » (lien de confirmation recliqué alors que
 *      le compte est déjà confirmé).
 *   2. /register affiche un message « error » (lien de confirmation sans identifiant).
 *
 * Pourquoi passer par /verifier-email ?
 *   C'est un moyen simple, sans formulaire ni token CSRF, de déclencher chez
 *   AuthController::verifyEmail() un addFlash() suivi d'une redirection vers
 *   /login ou /register : exactement le chemin qu'on veut vérifier.
 */
class AuthFlashMessagesTest extends AbstractE2ETestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Base propre : le test 1 crée un compte, et users.email est UNIQUE.
        $this->purgeDatabase();
    }

    // ─── Test 1 : /login affiche les messages « info » ───────────────────────

    /**
     * Un compte déjà confirmé reclique un lien sans signature valide.
     *
     * Flux attendu (AuthController::verifyEmail(), sous-cas c) :
     *   GET /verifier-email?id=X
     *   → le compte est déjà confirmé, mais sans signature valide on ne peut pas
     *     connecter la personne
     *   → addFlash('info', 'Ton compte est déjà confirmé…') + redirection vers /login
     *   → la page /login doit afficher ce message.
     */
    public function testLoginPageShowsInfoFlash(): void
    {
        $user = $this->createTestUser(
            email:    'deja.confirme@test.fr',
            password: 'TestPass12!',
            verified: true,
        );

        // Lien SANS paramètres signés (expires, token, signature) : la validation
        // de la signature échoue, comme pour un lien abîmé ou trop vieux.
        $this->client->request('GET', '/verifier-email?id=' . $user->getId());
        $this->assertResponseRedirects('/login');

        // On suit la redirection : c'est la page /login qui doit montrer le message.
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.auth-flash-info', 'déjà confirmé');
    }

    // ─── Test 2 : /register affiche les messages « error » ──────────────────

    /**
     * Un lien de confirmation sans identifiant de compte.
     *
     * Flux attendu (AuthController::verifyEmail()) :
     *   GET /verifier-email (sans ?id=)
     *   → addFlash('error', 'Lien de confirmation invalide…') + redirection vers /register
     *   → la page /register doit afficher ce message (avant : il restait en session).
     */
    public function testRegisterPageShowsErrorFlash(): void
    {
        $this->client->request('GET', '/verifier-email');
        $this->assertResponseRedirects('/register');

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.auth-flash-error', 'Lien de confirmation invalide');
    }
}
