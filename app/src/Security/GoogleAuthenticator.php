<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Enum\SignupProfileType;
use App\Exception\EmailNotVerifiedException;
use App\Repository\UserRepository;
use App\Service\AuthService;
use App\Service\SignupProfileSessionService;
use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Security\Authenticator\OAuth2Authenticator;
use League\OAuth2\Client\Provider\GoogleUser;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * GoogleAuthenticator gère l'authentification OAuth2 via Google.
 *
 * Fonctionnement :
 * 1. L'utilisateur clique "Se connecter avec Google" → GoogleController::connect()
 *    mémorise le choix « Artiste » ou « Structure » de la page d'inscription
 *    (?profil=organisation), puis redirige vers Google ;
 * 2. Google redirige vers /connect/google/callback avec un code d'autorisation ;
 * 3. Cet authenticator est déclenché sur cette route (supports()) ;
 * 4. Il échange le code contre un token, récupère l'email Google ;
 * 5. Si l'email existe en base → connexion, rôles inchangés. Sinon → création
 *    automatique du compte, avec les rôles du choix mémorisé (ADR-0046, D2) ;
 *    UserChecker refuse ensuite un compte existant pas encore confirmé :
 *    onAuthenticationFailure() envoie alors vers « Mot de passe oublié » ;
 * 6. La redirection après connexion est décidée par PostLoginRedirectResolver,
 *    exactement comme pour le formulaire de connexion.
 *
 * AuthenticationEntryPointInterface permet à Symfony de savoir où rediriger
 * un utilisateur non connecté qui tente d'accéder à une page protégée.
 */
class GoogleAuthenticator extends OAuth2Authenticator implements AuthenticationEntryPointInterface
{
    /**
     * Message de la page « Mot de passe oublié » quand Google retrouve un compte dont
     * l'adresse n'est pas encore confirmée (voir onAuthenticationFailure()).
     * Neutre : ni « tu » ni « vous ».
     */
    private const UNCONFIRMED_ACCOUNT_MESSAGE = 'Un compte existe déjà avec cette adresse email, mais elle n\'est pas encore confirmée. '
        . 'Pour accéder à ce compte, il suffit de demander ci-dessous un nouveau mot de passe : '
        . 'le lien, envoyé à cette adresse, confirme aussi le compte.';

    public function __construct(
        private readonly ClientRegistry               $clientRegistry,
        // Sert à start() et à onAuthenticationFailure() (retour vers /login, ou vers
        // « Mot de passe oublié » pour un compte pas encore confirmé).
        private readonly RouterInterface              $router,
        private readonly UserRepository               $userRepository,
        private readonly EntityManagerInterface       $em,
        private readonly UserPasswordHasherInterface  $passwordHasher,
        // Choix « Artiste » ou « Structure » gardé en session pendant l'aller-retour
        // chez Google (ADR-0046, D2), et signal « compte existant » (étape 0 bis du
        // résolveur). Toute la connaissance de ces clés de session reste dans ce service.
        private readonly SignupProfileSessionService  $signupProfileSession,
        // Même règle de rôles qu'une inscription par formulaire (applySignupProfile()).
        private readonly AuthService                  $authService,
        // Seule source de l'ordre des redirections après connexion (ADR-0046). Avant,
        // cet ordre était recopié ici, sans la page demandée avant la connexion.
        private readonly PostLoginRedirectResolver    $redirectResolver,
    ) {}

    /**
     * Indique à Symfony que cet authenticator ne doit s'activer QUE sur la route callback.
     * Pour toutes les autres routes, il retourne false (= ne pas intervenir).
     */
    public function supports(Request $request): ?bool
    {
        return $request->attributes->get('_route') === 'app_google_callback';
    }

    /**
     * Cœur de l'authenticator : récupère le token Google, en déduit l'utilisateur.
     * Retourne un Passport, l'objet Symfony qui représente « qui se connecte ».
     */
    public function authenticate(Request $request): Passport
    {
        // ADR-0046 (D2) : choix fait sur le bouton Google de la page d'inscription,
        // mémorisé par GoogleController::connect(). Lu et EFFACÉ tout de suite, avant
        // l'échange avec Google : il ne sert qu'une fois. Si Google échoue ensuite, le
        // choix est perdu, mais un nouveau clic le renvoie (le bouton porte ?profil=).
        $signupProfile = $this->signupProfileSession->pull($request->getSession());

        $client      = $this->clientRegistry->getClient('google');
        $accessToken = $this->fetchAccessToken($client);

        return new SelfValidatingPassport(
            new UserBadge(
                // L'identifiant unique du badge = le token d'accès Google
                $accessToken->getToken(),
                // Ce callable est appelé par Symfony pour charger l'utilisateur
                function () use ($accessToken, $client, $signupProfile, $request) {
                    /** @var GoogleUser $googleUser */
                    $googleUser = $client->fetchUserFromToken($accessToken);

                    $email = $googleUser->getEmail();

                    // Cherche un compte existant avec cet email, sans tenir compte
                    // des majuscules (ADR-0045). Google donne en général l'adresse
                    // en minuscules : avec une recherche exacte, une personne
                    // inscrite en « Alice@gmail.com » se retrouvait avec un second
                    // compte.
                    $user = $this->userRepository->findOneByEmailIgnoringCase($email);

                    if ($user === null) {
                        // Première connexion Google : création automatique du compte.
                        $user = new User();
                        $user->setEmail($email);
                        // Rôles selon le choix fait sur la page d'inscription, même règle
                        // que le formulaire /register (AuthService::applySignupProfile()) :
                        //   - « Artiste » (défaut, et bouton de la page de connexion) :
                        //     ROLE_ARTIST (ADR-0029, Option A) ;
                        //   - « Structure » : aucun rôle et marqueur de demande ; la
                        //     personne est ensuite envoyée vers /structure/register
                        //     (PostLoginRedirectResolver, étape 0).
                        // ROLE_USER est ajouté automatiquement par User::getRoles().
                        $this->authService->applySignupProfile($user, $signupProfile);
                        // Le mot de passe est aléatoire et haché : l'utilisateur ne s'en
                        // servira jamais puisqu'il se connecte via Google.
                        $user->setPassword(
                            $this->passwordHasher->hashPassword($user, bin2hex(random_bytes(20)))
                        );

                        // ── Email déjà vérifié par Google ────────────────────────
                        //
                        // Google garantit que l'email retourné par OAuth appartient
                        // à l'utilisateur et a été validé par Google lui-même.
                        // On marque donc directement isVerified=true pour ne pas
                        // bloquer les utilisateurs Google dans UserChecker::checkPreAuth().
                        //
                        // Sans ce flag, UserChecker bloquerait toute connexion Google
                        // car le compte aurait isVerified=false (valeur par défaut).
                        $user->setIsVerified(true);

                        $this->em->persist($user);
                        $this->em->flush();

                        return $user;
                    }

                    // Compte existant : ses rôles ne changent JAMAIS ici, quel que soit
                    // le choix du bouton (on ne transforme pas un compte artiste en
                    // demande de structure sur un simple clic). Si « Structure » avait
                    // été choisi, on le signale : PostLoginRedirectResolver (étape 0 bis)
                    // préviendra la personne au lieu d'ignorer son choix en silence.
                    if ($signupProfile === SignupProfileType::Organisation) {
                        $this->signupProfileSession->markExistingAccount($request->getSession());
                    }

                    return $user;
                }
            )
        );
    }

    /**
     * Appelé après une connexion réussie via Google OAuth.
     *
     * Même ordre de redirections que le formulaire de connexion : tout est décidé par
     * PostLoginRedirectResolver (demande de structure à envoyer, signal « compte
     * existant », matching, page demandée, admin, espace projets, structure validée,
     * tableau de bord). Changement assumé avec ADR-0046 : une connexion Google suit
     * désormais la page demandée avant la connexion, comme le formulaire.
     */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return $this->redirectResolver->resolve($request, $token);
    }

    /**
     * Appelé si la connexion échoue (token invalide, Google refuse, compte existant
     * pas encore confirmé refusé par UserChecker, etc.).
     *
     * Deux issues :
     *   - compte existant dont l'adresse n'est pas encore confirmée
     *     (EmailNotVerifiedException) → page « Mot de passe oublié », avec une
     *     explication (voir plus bas pourquoi) ;
     *   - tout autre échec → page de connexion, avec un message général.
     */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $session = $request->getSession();

        // ADR-0046 : un essai Google refusé ne doit pas laisser derrière lui le signal
        // « compte existant » (posé par authenticate() avant que UserChecker refuse le
        // compte) : sinon le message « Un compte existe déjà… » s'afficherait à la
        // connexion suivante, sans rapport avec elle.
        $this->signupProfileSession->pullExistingAccount($session);

        // ── Compte existant, adresse pas encore confirmée ─────────────────────
        //
        // Cas : inscription par le formulaire (mot de passe choisi à ce moment-là),
        // lien de confirmation jamais cliqué (perdu ou expiré), puis « Se connecter
        // avec Google » avec la même adresse, à la casse près (ADR-0045).
        // authenticate() retrouve ce compte, et UserChecker::checkPreAuth() le refuse.
        // Avant, la page disait seulement « La connexion via Google a échoué » :
        // réessayer échouait à chaque fois, sans aucune piste.
        //
        // POURQUOI ne pas confirmer le compte ici, puisque Google prouve la boîte ?
        // Le mot de passe de ce compte a été choisi par la personne qui l'a créé, et
        // rien ne prouve que c'était la propriétaire de l'adresse : n'importe qui peut
        // s'inscrire avec l'adresse d'une autre personne. Confirmer le compte garderait
        // ce mot de passe, et son auteur pourrait ensuite entrer dans le compte.
        // Même règle pour le lien de confirmation depuis le 29/12/2026 (ADR-0043) :
        // ouvert ailleurs que dans le navigateur de l'inscription, il demande ce mot
        // de passe avant de confirmer quoi que ce soit (AuthController::verifyEmail()).
        //
        // POURQUOI « Mot de passe oublié » plutôt que le renvoi du lien de confirmation ?
        // Le lien de réinitialisation part à la même adresse, et il REMPLACE le mot de
        // passe : celui choisi à la création ne sert plus à rien. Il confirme aussi
        // l'adresse (PasswordResetService::resetPassword()), puisqu'il prouve l'accès à
        // la boîte : après la réinitialisation, le compte s'ouvre, avec Google aussi.
        //
        // Formulation NEUTRE (ni « tu » ni « vous »), comme le refus du formulaire de
        // connexion : le type du compte (structure ou artiste) a été choisi par la
        // personne qui l'a créé, pas forcément par celle qui lit ce message.
        //
        // Rien du compte n'est mis en session : la page « Mot de passe oublié » reste la
        // page publique habituelle (champ vide, même réponse pour toutes les adresses).
        if ($exception instanceof EmailNotVerifiedException) {
            $this->addFlash($session, 'info', self::UNCONFIRMED_ACCOUNT_MESSAGE);

            return new RedirectResponse($this->router->generate('app_forgot_password'));
        }

        // Tout autre échec (Google refuse, code d'autorisation absent, trop d'essais…).
        // Formulation neutre : « Veuillez » vouvoyait tout le monde, artistes compris.
        $this->addFlash($session, 'error', 'La connexion via Google a échoué. Merci de réessayer.');

        return new RedirectResponse($this->router->generate('app_login'));
    }

    /**
     * Ajoute un message flash, affiché par la page d'arrivée
     * (auth/_flash_messages.html.twig).
     *
     * La session réelle de Symfony a un FlashBag ; SessionInterface ne le déclare
     * pas, d'où le contrôle de type avant getFlashBag().
     */
    private function addFlash(SessionInterface $session, string $type, string $message): void
    {
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $message);
        }
    }

    /**
     * Point d'entrée : si un utilisateur non connecté tente d'accéder à une page protégée,
     * on le redirige vers la page de login (et non directement vers Google).
     */
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new RedirectResponse($this->router->generate('app_login'));
    }
}
