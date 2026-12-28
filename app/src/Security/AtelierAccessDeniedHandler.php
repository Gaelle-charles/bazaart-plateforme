<?php

declare(strict_types=1);

namespace App\Security;

use App\Security\Voter\AtelierVoter;
use App\Security\Voter\StructureVoter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;

/**
 * Refus d'accès à « Mon atelier » pour un compte structure (ADR-0044, D6).
 *
 * Une structure validée (ou une demande de compte structure) n'a pas « Mon atelier » :
 * AtelierVoter exige ROLE_ARTIST, et la règle « Structure seulement » le retire à la
 * validation. Une ancienne artiste devenue structure garde pourtant ses chemins vers
 * l'atelier : la page mémorisée par le pare-feu quand sa session a expiré (suivie après
 * la connexion), un favori du navigateur, ou l'ancien lien /resources/favorites
 * (redirigé en 301 vers l'atelier). Au lieu de la page 403 brute, on la renvoie vers
 * son espace avec un message.
 *
 * Déclaré sur le pare-feu « main » de security.yaml (access_denied_handler). Symfony
 * ne l'appelle que pour un compte PLEINEMENT connecté (un visiteur, ou une connexion
 * par cookie « se souvenir de moi », reçoit toujours la page de connexion). Pour tout
 * autre refus, il renvoie null : Symfony affiche alors la page 403 habituelle. Ce
 * n'est pas une règle d'accès : il ne change que la réponse à un refus déjà décidé.
 */
final class AtelierAccessDeniedHandler implements AccessDeniedHandlerInterface
{
    /** Message affiché dans l'espace d'arrivée. Public pour que les tests vérifient le texte exact. */
    public const string MESSAGE = 'Mon atelier est réservé aux comptes artistes.';

    /** Préfixe des adresses de « Mon atelier » (AtelierController, #[Route('/atelier')]). */
    private const string ATELIER_PATH = '/atelier';

    public function __construct(
        // isGranted() applique la hiérarchie des rôles et les voters : on ne lit jamais
        // getRoles() pour décider.
        private readonly AuthorizationCheckerInterface $authChecker,
        // Génère l'adresse de l'espace d'arrivée à partir du nom de route.
        private readonly RouterInterface $router,
    ) {}

    public function handle(Request $request, AccessDeniedException $accessDeniedException): ?Response
    {
        // On n'intervient que pour une PAGE de l'atelier ouverte dans le navigateur :
        //   - méthode GET seulement : les formulaires et les appels JavaScript de
        //     l'atelier (glisser-déposer, notes) sont en POST et gardent leur 403 ;
        //   - pas un appel XHR : le script appelant attend une réponse d'erreur, pas une
        //     redirection vers une page HTML ;
        //   - chemin /atelier ou /atelier/… seulement (et non toute adresse qui commence
        //     par « /atelier », comme une future page « /ateliers-… ») ;
        //   - le compte n'a PAS AtelierVoter::ACCESS : si le refus ne vient pas de
        //     l'atelier lui-même (la candidature d'une autre artiste, par exemple), la
        //     page 403 reste la bonne réponse.
        $path = $request->getPathInfo();
        if (
            !$request->isMethod('GET')
            || $request->isXmlHttpRequest()
            || ($path !== self::ATELIER_PATH && !str_starts_with($path, self::ATELIER_PATH . '/'))
            || $this->authChecker->isGranted(AtelierVoter::ACCESS)
        ) {
            return null;
        }

        // Où renvoyer la personne :
        //   - structure validée (« Structure seulement ») → son espace structure ;
        //   - demande de compte structure (à envoyer, envoyée ou refusée) → le tableau
        //     de bord, qui affiche l'état de sa demande ;
        //   - tout autre compte (membre sans rôle, par exemple) → page 403 habituelle.
        if ($this->authChecker->isGranted(StructureVoter::STRUCTURE_ONLY)) {
            $route = 'app_structure_dashboard';
        } elseif ($this->authChecker->isGranted(StructureVoter::STRUCTURE_PENDING)) {
            $route = 'app_dashboard';
        } else {
            return null;
        }

        // Message affiché par les deux espaces (base_dashboard.html.twig affiche les
        // messages flash). La session réelle de Symfony a un FlashBag ; SessionInterface
        // ne le déclare pas, d'où le contrôle de type avant getFlashBag().
        if ($request->hasSession()) {
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('info', self::MESSAGE);
            }
        }

        return new RedirectResponse($this->router->generate($route));
    }
}
