<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * LoginSuccessHandler : redirection après une connexion réussie par le formulaire.
 *
 * Ce handler est déclaré dans security.yaml (firewalls.main.form_login.success_handler)
 * et remplace la redirection par défaut de Symfony (default_target_path). Il sert aussi
 * à Security::login() avec l'authentificateur form_login, utilisé par le lien de
 * confirmation d'email (AuthController::verifyEmail()).
 *
 * Il ne décide plus rien lui-même : l'ordre des redirections est écrit une seule fois,
 * dans PostLoginRedirectResolver (ADR-0044), qui sert aussi à la connexion Google.
 * Rappel de cet ordre (le détail et les raisons sont dans le résolveur) :
 *
 *   0. demande de compte structure à envoyer → /structure/register ;
 *   0 bis. bouton Google « Structure » sur un compte existant sans demande
 *      → message, puis /structure/register ;
 *   1. données du formulaire de matching en session → accueil #swipe-section
 *      (seulement si le compte a droit au matching, sinon elles sont effacées) ;
 *   2. page demandée avant la connexion, si elle est sur ce site ;
 *   3. admin → tableau de bord admin ;
 *   4. espace projets → vue d'ensemble des projets ;
 *   5. structure validée (« Structure seulement ») → /structure/dashboard ;
 *   6. sinon → tableau de bord.
 *
 * CONVENTION SYMFONY :
 *   AuthenticationSuccessHandlerInterface est l'interface standard pour personnaliser
 *   la redirection après connexion dans le pare-feu form_login.
 */
class LoginSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(
        // Seule source de l'ordre des redirections après connexion (ADR-0044).
        private readonly PostLoginRedirectResolver $redirectResolver,
    ) {}

    /**
     * Appelé automatiquement par Symfony Security après une authentification réussie
     * via form_login (formulaire email et mot de passe, ou Security::login()).
     *
     * IMPORTANT : la signature DOIT correspondre EXACTEMENT à l'interface
     * AuthenticationSuccessHandlerInterface (2 paramètres : Request + TokenInterface).
     * Symfony n'appelle ce handler qu'avec ces 2 arguments. Un 3e paramètre
     * obligatoire provoquerait une ArgumentCountError au login (cassé).
     */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token): ?Response
    {
        return $this->redirectResolver->resolve($request, $token);
    }
}
