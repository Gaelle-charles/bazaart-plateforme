<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Security\Voter\MatchingVoter;
use App\Security\Voter\StructureVoter;
use App\Service\MatchingFormSessionService;
use App\Service\SignupProfileSessionService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Où envoyer la personne juste après sa connexion (ADR-0044).
 *
 * C'est la SEULE source de l'ordre des redirections après connexion. Avant ADR-0044,
 * cet ordre était écrit deux fois (LoginSuccessHandler et GoogleAuthenticator), et la
 * copie Google ignorait la page demandée. Trois entrées passent désormais par ici :
 *   - le formulaire de connexion (LoginSuccessHandler, success_handler de security.yaml) ;
 *   - Google (GoogleAuthenticator::onAuthenticationSuccess()) ;
 *   - Security::login() avec l'authentificateur form_login (lien de confirmation
 *     d'email dans AuthController::verifyEmail()), qui appelle LoginSuccessHandler.
 *
 * Ordre de priorité (le premier cas qui s'applique gagne) :
 *
 *   0. « Structure » choisi à l'inscription, demande pas encore envoyée
 *      → /structure/register (même si une page était demandée avant) ;
 *   0 bis. Bouton Google « Structure » alors que l'adresse avait déjà un compte sans
 *      demande (ni structure validée, ni admin) → message, puis /structure/register ;
 *   1. Données du formulaire de matching en session → accueil #swipe-section,
 *      seulement si le compte a droit au matching (MatchingVoter::MATCHING_FORM) ;
 *      sinon ces données sont effacées et on passe au cas suivant ;
 *   2. Page demandée avant la connexion (target_path), seulement si elle est sur ce
 *      site ; sinon elle est oubliée ;
 *   3. Admin → tableau de bord admin ;
 *   4. Membre de l'espace projets → vue d'ensemble des projets ;
 *   5. Structure validée (« Structure seulement ») → /structure/dashboard ;
 *   6. Sinon → tableau de bord.
 *
 * Effets sur la session (même si l'appelant ignore la réponse, comme « Je suis
 * finalement artiste ») : le signal « compte existant » est toujours effacé, la page
 * mémorisée est retirée dès qu'elle est lue ou rendue inutile, et les données de
 * matching sont effacées pour un compte qui n'a pas droit au matching.
 *
 * Le token est déjà en place quand ce service est appelé (Symfony l'enregistre avant
 * d'appeler le gestionnaire de succès) : isGranted() fonctionne.
 */
final class PostLoginRedirectResolver
{
    // TargetPathTrait fournit getTargetPath() et removeTargetPath(), les méthodes
    // officielles de Symfony pour lire et effacer la page mémorisée avant /login
    // (clé de session « _security.main.target_path »).
    use TargetPathTrait;

    /**
     * Message de l'étape 0 bis. Public pour que les tests vérifient le texte exact.
     * « vous » : la personne vient de choisir « Structure ».
     */
    public const string EXISTING_ACCOUNT_MESSAGE = 'Un compte existe déjà avec cette adresse. Pour en faire un compte structure, envoyez la demande ci-dessous.';

    /**
     * Chemin relatif sur ce site : commence par « / », pas suivi de « / » ni de « \ »
     * (sinon URL sans schéma vers un autre site : « //evil.example », et les navigateurs
     * lisent « \ » comme « / »), et aucun caractère de contrôle ni espace jusqu'à la fin.
     * \z et non $ : $ accepterait un saut de ligne final.
     * Pourquoi refuser les caractères de contrôle : les navigateurs retirent tabulations
     * et sauts de ligne d'une URL (norme WHATWG), donc « / + tabulation + /evil.example »
     * deviendrait « //evil.example ».
     *
     * Publique : AuthController::login() l'utilise aussi pour filtrer ?_target_path,
     * pour n'avoir qu'une règle. Le résolveur revérifie de toute façon la valeur lue en
     * session (une valeur écrite par un ancien code ou par un autre chemin ne passe pas
     * sans contrôle).
     */
    public const string SAFE_RELATIVE_PATH = '#^/(?![/\\\\])[^\x00-\x20\x7F]*\z#';

    /**
     * Nom du pare-feu (security.yaml, firewalls.main). Codé en dur : le gestionnaire du
     * formulaire de connexion ne reçoit pas ce nom, et getTargetPath() en a besoin pour
     * lire la bonne clé de session.
     */
    private const string FIREWALL_NAME = 'main';

    public function __construct(
        // Génère les adresses à partir des noms de routes (jamais d'URL écrite à la main).
        private readonly RouterInterface $router,
        // isGranted() applique la hiérarchie des rôles et les voters : on ne lit jamais
        // getRoles() pour décider (un admin hérite de ROLE_ARTIST et de ROLE_STRUCTURE).
        private readonly AuthorizationCheckerInterface $authChecker,
        // Toute la connaissance des clés de session du matching reste dans ce service.
        private readonly MatchingFormSessionService $matchingFormSession,
        // Signal « compte existant » posé par GoogleAuthenticator (étape 0 bis).
        private readonly SignupProfileSessionService $signupProfileSession,
    ) {}

    public function resolve(Request $request, TokenInterface $token): RedirectResponse
    {
        $session = $request->getSession();
        $user    = $token->getUser();

        // ── 0. Demande de compte structure à envoyer ─────────────────────────────
        //
        // « Structure » choisi à l'inscription (formulaire ou Google), formulaire de
        // demande pas encore envoyé : la personne n'a rien d'autre à faire sur la
        // plateforme tant que la demande n'est pas partie. On l'y envoie à chaque
        // connexion, et on oublie ce qui l'aurait menée ailleurs :
        //   - le signal « compte existant » (sans objet ici, et il ne doit pas
        //     ressortir à la connexion suivante) ;
        //   - la page demandée avant la connexion ;
        //   - les données du formulaire de matching (réservé aux artistes).
        // Le voter (STRUCTURE_PENDING) écarte un compte qui aurait le marqueur mais
        // aussi ROLE_ARTIST ou ROLE_STRUCTURE (un admin, par exemple).
        if (
            $user instanceof User
            && $user->isAwaitingStructureApplication()
            && $this->authChecker->isGranted(StructureVoter::STRUCTURE_PENDING)
        ) {
            $this->signupProfileSession->pullExistingAccount($session);
            $this->removeTargetPath($session, self::FIREWALL_NAME);
            $this->matchingFormSession->clearSession($session);

            return new RedirectResponse($this->router->generate('app_structure_register'));
        }

        // ── 0 bis. Bouton Google « Structure » sur un compte qui existait déjà ───
        //
        // GoogleAuthenticator n'applique le choix qu'à un NOUVEAU compte : un compte
        // existant garde ses rôles. Plutôt que d'ignorer le choix en silence, on le dit,
        // et on ouvre le formulaire de demande quand une demande a un sens pour ce
        // compte : aucune demande en cours, pas une structure validée, pas un admin.
        // pullExistingAccount() est appelé EN PREMIER (avant les autres conditions)
        // pour que le signal soit effacé dans tous les cas : le message ne doit
        // s'afficher qu'une fois.
        if (
            $this->signupProfileSession->pullExistingAccount($session)
            && $user instanceof User
            && $user->getStructureRequestStatus() === null
            && !$this->authChecker->isGranted(StructureVoter::STRUCTURE_ONLY)
            && !$this->authChecker->isGranted('ROLE_ADMIN')
        ) {
            // La session réelle de Symfony a un FlashBag ; SessionInterface ne le
            // déclare pas, d'où le contrôle de type avant getFlashBag().
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('info', self::EXISTING_ACCOUNT_MESSAGE);
            }
            $this->removeTargetPath($session, self::FIREWALL_NAME);
            $this->matchingFormSession->clearSession($session);

            return new RedirectResponse($this->router->generate('app_structure_register'));
        }

        // ── 1. Formulaire de matching commencé avant la connexion ────────────────
        //
        // Le visiteur a commencé le formulaire de matching de l'accueil avant de se
        // connecter : son intention première est d'y revenir. Ce cas passe AVANT la
        // page mémorisée (bug constaté autrefois : un target_path=/forum ancien
        // détournait la personne du matching), et ce target_path est donc oublié.
        // Seulement si le compte a droit au matching : une structure (validée ou en
        // attente) n'y a pas droit, ses données sont effacées et on passe au cas suivant.
        // '#swipe-section' est ajouté à la main : generate() ne gère pas les ancres.
        if ($this->matchingFormSession->hasSessionData($session)) {
            if ($this->authChecker->isGranted(MatchingVoter::MATCHING_FORM)) {
                $this->removeTargetPath($session, self::FIREWALL_NAME);

                return new RedirectResponse($this->router->generate('app_home') . '#swipe-section');
            }
            $this->matchingFormSession->clearSession($session);
        }

        // ── 2. Page demandée avant la connexion ──────────────────────────────────
        //
        // Symfony mémorise la page protégée qu'un visiteur essayait d'ouvrir
        // (ExceptionListener), et AuthController::login() mémorise ?_target_path.
        // Elle ne sert qu'une fois, comme dans le gestionnaire par défaut de Symfony :
        // on la retire de la session AVANT de la vérifier, qu'elle soit suivie ou non.
        // Elle n'est suivie que si elle est sur ce site (protection contre les
        // redirections ouvertes vers un site tiers, vecteur d'hameçonnage).
        $targetPath = $this->getTargetPath($session, self::FIREWALL_NAME);
        if ($targetPath !== null && $targetPath !== '') {
            $this->removeTargetPath($session, self::FIREWALL_NAME);
            if ($this->isSafeTargetPath($targetPath, $request)) {
                return new RedirectResponse($targetPath);
            }
        }

        // ── 3 à 6. Page d'accueil selon le type de compte ────────────────────────
        //
        // ROLE_ADMIN et ROLE_PROJECT restent des isGranted() sur un rôle : ce n'est pas
        // une décision d'accès, seulement le choix d'une page d'accueil.

        // 3. Admin : son tableau de bord dédié (la hiérarchie lui donne tous les rôles,
        //    il doit donc passer avant les cas suivants).
        if ($this->authChecker->isGranted('ROLE_ADMIN')) {
            return new RedirectResponse($this->router->generate('app_admin_dashboard'));
        }

        // 4. Espace projets (ADR-0037) : une membre de l'équipe projets qui n'est PAS
        //    admin n'a pas accès au cockpit admin, elle arrive sur ses projets.
        if ($this->authChecker->isGranted('ROLE_PROJECT')) {
            return new RedirectResponse($this->router->generate('app_admin_pm_overview'));
        }

        // 5. Structure validée sans profil artiste (« Structure seulement ») : son espace.
        //    /dashboard reste accessible (inscriptions aux événements, abonnement).
        if ($this->authChecker->isGranted(StructureVoter::STRUCTURE_ONLY)) {
            return new RedirectResponse($this->router->generate('app_structure_dashboard'));
        }

        // 6. Tous les autres comptes (artistes, demandes envoyées ou refusées) : le
        //    tableau de bord, qui affiche l'état de la demande le cas échéant.
        return new RedirectResponse($this->router->generate('app_dashboard'));
    }

    /**
     * Vrai si la page mémorisée est sur ce site. Deux formes existent :
     *   - un chemin relatif (« /mon-profil »), enregistré par AuthController::login()
     *     à partir de ?_target_path ;
     *   - une URL absolue sur l'hôte courant (« https://bazaart.fr/atelier »),
     *     enregistrée par le pare-feu de Symfony, qui mémorise $request->getUri().
     * Une URL absolue doit commencer par le schéma et l'hôte courants SUIVIS de « / » :
     * après ce « / », plus rien ne peut changer de site. Sans ce « / » final,
     * « http://localhost.evil.example/ » passerait pour « http://localhost ».
     * Aucun caractère de contrôle ni espace n'est accepté, pour la même raison que
     * dans SAFE_RELATIVE_PATH.
     */
    private function isSafeTargetPath(string $targetPath, Request $request): bool
    {
        if (preg_match(self::SAFE_RELATIVE_PATH, $targetPath) === 1) {
            return true;
        }

        return str_starts_with($targetPath, $request->getSchemeAndHttpHost() . '/')
            && preg_match('/[\x00-\x20\x7F]/', $targetPath) !== 1;
    }
}
