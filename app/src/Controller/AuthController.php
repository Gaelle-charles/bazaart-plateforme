<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\RegisterDTO;
use App\Entity\User;
use App\Enum\SignupProfileType;
use App\Exception\EmailNotVerifiedException;
use App\Repository\UserRepository;
use App\Security\PostLoginRedirectResolver;
use App\Security\Voter\MatchingVoter;
use App\Security\Voter\StructureVoter;
use App\Service\AuthService;
use App\Service\EmailVerificationService;
use App\Service\MatchingFormSessionService;
use App\Service\PendingVerificationSessionService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;

/**
 * AuthController — Gère l'authentification et la vérification d'email.
 *
 * Responsabilités :
 *   - login()                  : formulaire de connexion
 *   - logout()                 : déconnexion (géré par Symfony Security)
 *   - register()               : inscription + envoi email de confirmation
 *   - checkEmail()             : page "vérifie ta boîte mail" après inscription, ou
 *                                champ email pour redemander un lien sans session
 *   - verifyEmail()            : validation du lien de confirmation cliqué ; hors du
 *                                navigateur de l'inscription, demande du mot de passe
 *                                choisi à l'inscription (29/12/2026, ADR-0043)
 *   - resendVerificationEmail(): renvoyer l'email de confirmation (réponse neutre)
 *
 * Convention Symfony :
 *   Ce contrôleur est volontairement thin (mince) — pas de logique métier ici.
 *   Toute la logique est déléguée à AuthService et EmailVerificationService.
 */
class AuthController extends AbstractController
{
    // TargetPathTrait fournit saveTargetPath()/getTargetPath()/removeTargetPath() —
    // les méthodes officielles Symfony pour lire/écrire l'URL cible mémorisée en
    // session avant une redirection vers /login. Utilisé ici (ADR-0033) pour le
    // mur de connexion matching : cf. login() ci-dessous.
    use TargetPathTrait;

    /**
     * Injection par autowiring :
     *   - AuthService               : logique d'inscription (hachage, vérification doublon email)
     *   - EmailVerificationService  : génération URL signée + envoi email de confirmation
     *   - UserRepository            : retrouver l'utilisateur pour la vérification
     *   - RateLimiterFactory $registerLimiter : limite les créations de comptes (5/15min/IP)
     *   - RateLimiterFactory $verifyEmailLimiter : limite les renvois d'email (3/10min/email)
     *   - RateLimiterFactory $verifyEmailPasswordLimiter : limite les essais du mot de
     *                                 passe demandé au clic sur le lien (5/15min/compte)
     *   - Security                  : connexion programmatique après vérification email (Lot 1)
     *
     * Note : le rate limiting de /login est géré automatiquement par Symfony Security
     * via login_throttling dans security.yaml — aucun code nécessaire ici.
     */
    /**
     * Clé de session pour l'intent d'inscription.
     * Valeur possible : 'matching' (indique que l'utilisateur vient du mur de connexion
     * matching de la home, cf. ADR-0033 — 'artist' est l'ancienne valeur, normalisée
     * en 'matching' dès la capture dans register()).
     * Depuis ADR-0033, ce signal de SESSION n'est plus qu'un REPLI : l'intention
     * "source de vérité" voyage désormais dans le LIEN de confirmation lui-même
     * (cf. EmailVerificationService::sendVerificationEmail() et verifyEmail()).
     * ADR-0046 : effacé à une inscription « Structure » et à la confirmation d'email
     * d'un compte sans droit au matching (le matching donnerait ROLE_ARTIST).
     */
    private const SESSION_INTENT_KEY = 'bazaart_register_intent';

    // Nom du firewall (security.yaml → firewalls.main). Même valeur que dans
    // PostLoginRedirectResolver : TargetPathTrait en a besoin pour lire/écrire la bonne
    // clé de session ('_security.main.target_path').
    private const FIREWALL_NAME = 'main';

    /**
     * Intention du jeton CSRF du formulaire qui demande le mot de passe au clic sur
     * le lien (verifyEmail(), cas 2). Jeton gardé en session, comme 'resend_verify'.
     */
    private const PASSWORD_STEP_CSRF_ID = 'verify_email_password';

    public function __construct(
        private readonly AuthService                $authService,
        private readonly EmailVerificationService   $emailVerificationService,
        private readonly UserRepository             $userRepository,
        private readonly RateLimiterFactory         $registerLimiter,
        private readonly RateLimiterFactory         $verifyEmailLimiter,
        // Essais du mot de passe demandé quand le lien est ouvert ailleurs que dans
        // le navigateur de l'inscription (verifyEmail(), décision de Gaëlle du
        // 29/12/2026, ADR-0043) : 5 par compte en 15 minutes.
        private readonly RateLimiterFactory         $verifyEmailPasswordLimiter,
        // Logger injecté pour tracer les abus de rate limiting sur le renvoi d'email
        // (détection d'un attaquant qui tenterait de spammer la boîte d'un utilisateur).
        // Symfony autorise LoggerInterface dans les contrôleurs via autowiring.
        private readonly LoggerInterface            $logger,
        // Security (Symfony\Bundle\SecurityBundle\Security) est le service central
        // de Symfony Security. Sa méthode login() permet de connecter un utilisateur
        // par programmation, sans passer par le formulaire de login.
        // C'est l'API recommandée depuis Symfony 6.2 (remplace LoginContext + TokenStorage).
        private readonly Security                   $security,
        // MatchingFormSessionService injecté pour lire si des données de matching
        // sont stockées en session (pré-remplissage de l'onboarding après inscription).
        private readonly MatchingFormSessionService $matchingFormSession,
        // Adresse en attente de confirmation et choix d'inscription de ce navigateur :
        // pronom (« vous » ou « tu ») de la page de confirmation et de ses messages.
        private readonly PendingVerificationSessionService $pendingVerificationSession,
    ) {}

    // ─── Route : /login ───────────────────────────────────────────────────────

    #[Route('/login', name: 'app_login')]
    public function login(Request $request, AuthenticationUtils $authenticationUtils): Response
    {
        // Redirige si déjà connecté (vers le bon dashboard selon le rôle)
        if ($this->getUser()) {
            return $this->isGranted('ROLE_ADMIN')
                ? $this->redirectToRoute('app_admin_dashboard')
                : $this->redirectToRoute('app_dashboard');
        }

        // ── Captation de ?_target_path (ADR-0033, mur de connexion matching) ──
        //
        // Le mur de connexion (matching/_matching_login_wall.html.twig) pose un
        // lien "Se connecter" avec ?_target_path=<url de la section matching>.
        //
        // POURQUOI le lire ICI plutôt que compter sur Symfony pour le faire seul ?
        // Le mécanisme AUTOMATIQUE de Symfony (ExceptionListener::startAuthentication())
        // ne mémorise le target_path en session QUE lorsqu'un utilisateur non connecté
        // tente d'accéder à une page PROTÉGÉE (il intercepte une AccessDeniedException).
        // Ici, la home et le mur de connexion sont des pages PUBLIQUES : aucune exception
        // n'est levée, donc rien n'est mémorisé automatiquement. On reproduit donc
        // manuellement le même mécanisme standard (TargetPathTrait::saveTargetPath()),
        // que PostLoginRedirectResolver lira ensuite via getTargetPath() (priorité 2,
        // après la demande de compte structure à envoyer et les données de matching en
        // session : voir l'ordre complet dans PostLoginRedirectResolver).
        //
        // Sécurité (open redirect) : on n'accepte qu'un chemin RELATIF local.
        //
        // ⚠️ FAILLE CORRIGÉE (relecture ADR-0033) : la validation précédente
        // rejetait uniquement '//evil.com' (protocol-relative avec DEUX slashs),
        // mais laissait passer '/\evil.com'. Or les NAVIGATEURS normalisent le
        // backslash '\' en slash '/' dans une URL avant de la résoudre : pour
        // le navigateur, '/\evil.com' est ÉQUIVALENT à '//evil.com', donc une
        // URL protocol-relative vers le domaine externe "evil.com" : exactement
        // le même open-redirect, juste avec un caractère différent. Un lien
        // "https://bazaart.fr/login?_target_path=/\evil.com" envoyé par email/SMS
        // suffisait à rediriger, juste après une connexion réussie sur le VRAI
        // bazaart.fr, vers un site tiers : un vecteur d'hameçonnage crédible.
        //
        // ADR-0046 : même règle que le résolveur, écrite une seule fois
        // (PostLoginRedirectResolver::SAFE_RELATIVE_PATH). Le chemin commence par '/',
        // le caractère suivant n'est NI '/' NI '\', et AUCUN caractère de contrôle ni
        // espace n'est accepté jusqu'à la fin : les navigateurs retirent tabulations et
        // sauts de ligne d'une URL, donc '/' + tabulation + '/evil.example' deviendrait
        // '//evil.example'. L'ancienne expression ('#^/(?![/\\\\])#') laissait passer
        // ce cas. Le résolveur revérifie de toute façon la valeur lue en session avant
        // de rediriger (défense en profondeur). preg_match retourne 1 si ça matche.
        if ($request->isMethod('GET')) {
            $targetPath = $request->query->get('_target_path');
            if (
                is_string($targetPath)
                && $targetPath !== ''
                && preg_match(PostLoginRedirectResolver::SAFE_RELATIVE_PATH, $targetPath) === 1
            ) {
                $this->saveTargetPath($request->getSession(), self::FIREWALL_NAME, $targetPath);
            }
        }

        // getLastAuthenticationError() lit le refus mis en session par Symfony Security
        // lors du POST /login échoué (puis l'efface : il ne s'affiche qu'une fois).
        $error        = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();

        return $this->render('auth/login.html.twig', [
            'last_username' => $lastUsername,
            'error'         => $error,
            // Refus « adresse email pas encore confirmée » (UserChecker) : la page
            // propose, sous le message, un bouton pour recevoir un nouveau lien à
            // l'adresse que la personne vient de saisir, sans avoir à la retaper.
            // On teste la CLASSE de l'exception, pas le texte du message (fiable même
            // si le texte change). L'adresse saisie doit exister pour remplir le bouton.
            'offer_verification_resend' => $error instanceof EmailNotVerifiedException
                && $lastUsername !== '',
        ]);
    }

    // ─── Route : /logout ──────────────────────────────────────────────────────

    #[Route('/logout', name: 'app_logout')]
    public function logout(): void
    {
        // Géré automatiquement par Symfony Security
    }

    // ─── Route : /register ────────────────────────────────────────────────────

    #[Route('/register', name: 'app_register', methods: ['GET', 'POST'])]
    public function register(Request $request): Response
    {
        if ($this->getUser()) {
            return $this->isGranted('ROLE_ADMIN')
                ? $this->redirectToRoute('app_admin_dashboard')
                : $this->redirectToRoute('app_dashboard');
        }

        // ── Choix « Artiste » ou « Structure » (ADR-0046, D1) ──────────────────
        //
        // Le choix visible s'appelle « Structure » ; la valeur technique reste
        // 'organisation' (SignupProfileType::Organisation).
        //   - en GET, il vient de l'adresse (?profil=organisation) : lien partagé,
        //     choix sans JavaScript, retour après la limite de débit ci-dessous ;
        //   - en POST, il vient du champ caché profile_type du formulaire.
        // Liste blanche : toute autre valeur (ou aucune) donne « Artiste », le défaut.
        // Calculé AVANT le bloc de limite de débit, pour que ce bloc garde le choix.
        // Un paramètre envoyé en tableau (profil[]=…) répond 400 (getString()).
        $profileType = SignupProfileType::fromRequestValue(
            $request->isMethod('POST')
                ? $request->request->getString('profile_type')
                : $request->query->getString('profil')
        );

        // ── Capture du paramètre ?intent=matching (ADR-0033) ───────────────────
        //
        // Le mur de connexion matching (matching/_matching_login_wall.html.twig)
        // pose ?intent=matching sur le CTA "S'inscrire pour matcher".
        //
        // 'artist' reste accepté pour compatibilité : MatchingFormController::submit()
        // conserve un Flux A résiduel (filet de sécurité contre un POST direct sans
        // authentification, cf. sa doc) qui redirige encore vers /register?intent=artist.
        // Les deux valeurs désignent la MÊME intention (revenir au matching après
        // confirmation d'email) — on les normalise ici en une seule valeur 'matching'.
        //
        // On stocke l'intent en session pour l'utiliser au moment de l'envoi de l'email
        // de confirmation (cf. sendVerificationEmail() plus bas) : l'intention est alors
        // recopiée dans le LIEN signé (extraParams), ce qui la rend device-independent
        // (cf. EmailVerificationService::sendVerificationEmail() et verifyEmail() ci-dessous).
        //
        // On ne lit l'intent QUE sur les GET (pas sur les POST de soumission du formulaire)
        // pour éviter qu'un POST malveillant manipule le flux de redirection.
        if ($request->isMethod('GET')) {
            $intent = $request->query->get('intent');
            if ($intent === 'artist' || $intent === 'matching') {
                // Stocke l'intent en session — survivra jusqu'à l'envoi de l'email
                // de confirmation (POST de ce même formulaire, même session/appareil).
                $request->getSession()->set(self::SESSION_INTENT_KEY, 'matching');
            }
        }

        $error = null;

        if ($request->isMethod('POST')) {
            // ── Rate limiting sur /register ────────────────────────────────────
            // On crée un "jeton" identifié par l'IP de la requête.
            // consume(1) décrémente le compteur de 1 et retourne un RateLimit.
            // Si la limite (5/15 min) est dépassée, isAccepted() renvoie false.
            $limiter = $this->registerLimiter->create($request->getClientIp() ?? 'unknown');
            $limit = $limiter->consume(1);

            if (!$limit->isAccepted()) {
                // Calcul du temps d'attente pour informer l'utilisateur
                $retryAfter = $limit->getRetryAfter()->getTimestamp() - time();
                $minutes    = (int) ceil($retryAfter / 60);

                $this->addFlash('error', sprintf(
                    'Trop de tentatives d\'inscription. Veuillez réessayer dans %d minute%s.',
                    $minutes,
                    $minutes > 1 ? 's' : ''
                ));

                // ADR-0046 : le choix « Structure » survit au refus pour excès de
                // tentatives (la page se rouvre avec ce choix présélectionné).
                return $this->redirectToRoute('app_register', $profileType === SignupProfileType::Organisation
                    ? ['profil' => SignupProfileType::Organisation->value]
                    : []);
            }

            // Validation du token CSRF avant tout traitement du formulaire.
            // isCsrfTokenValid() compare le token soumis avec celui stocké en session,
            // en utilisant l'identifiant 'registration' défini dans le template Twig.
            if (!$this->isCsrfTokenValid('registration', $request->request->get('_csrf_token'))) {
                return $this->renderRegister(
                    'Token de sécurité invalide. Veuillez recharger la page et réessayer.',
                    $profileType,
                );
            }

            $dto = RegisterDTO::fromArray($request->request->all());

            if ($dto === null) {
                // RegisterDTO::fromArray() retourne null si l'un des champs OBLIGATOIRES est absent :
                //   - first_name (prénom)
                //   - last_name (nom de famille)
                //   - email
                //   - password
                //   - confirm_password
                // Le display_name (nom affiché) est lui facultatif → null ne cause pas ce message.
                $error = 'Le prénom, le nom, l\'email, le mot de passe et sa confirmation sont obligatoires.';
            } elseif (!$dto->isEmailValid()) {
                $error = 'Adresse email invalide.';
            } elseif (!$dto->isPasswordStrong()) {
                // Message conforme à la politique CDC §9 : 10 chars, 1 majuscule, 1 chiffre
                $error = 'Le mot de passe doit contenir au moins 10 caractères, une lettre majuscule et un chiffre.';
            } elseif (!$dto->doPasswordsMatch()) {
                // Vérification que les deux saisies du mot de passe sont identiques
                $error = 'Les mots de passe ne correspondent pas.';
            } else {
                $user = $this->authService->register($dto);

                if ($user === null) {
                    $error = 'Cet email est déjà utilisé.';
                } else {
                    // Choix fait à l'inscription, tel que le DTO l'a lu et que
                    // AuthService::register() l'a appliqué aux rôles du compte.
                    $isStructureSignup = $dto->profileType === SignupProfileType::Organisation;

                    if ($isStructureSignup) {
                        // ── Inscription « Structure » (ADR-0046, D1) ─────────────
                        //
                        // Le compte n'est pas artiste : le lien de confirmation part
                        // SANS intention matching, et rien ne doit le ramener vers le
                        // formulaire de matching (qui donnerait ROLE_ARTIST). On efface
                        // donc l'intention capturée en GET (?intent=matching) et les
                        // données du formulaire de matching de l'accueil. Après la
                        // confirmation, la personne arrive sur /structure/register
                        // (verifyEmail() et PostLoginRedirectResolver).
                        $intentForLink = null;
                        $request->getSession()->remove(self::SESSION_INTENT_KEY);
                        $this->matchingFormSession->clearSession($request->getSession());
                    } else {
                        // ADR-0033 : si l'intention "matching" a été capturée en session
                        // (GET /register?intent=matching ci-dessus, même appareil/session que
                        // ce POST), on la transmet au service pour qu'elle soit incluse dans
                        // le LIEN signé lui-même : elle fonctionne alors sur n'importe quel
                        // appareil, contrairement à un simple signal de session
                        // (cf. EmailVerificationService).
                        $intentForLink = $request->getSession()->get(self::SESSION_INTENT_KEY) === 'matching'
                            ? 'matching'
                            : null;
                    }

                    // ── Envoi de l'email de confirmation ────────────────────────
                    //
                    // On envoie l'email APRÈS que le user est persisté en BDD
                    // (l'id est nécessaire pour générer la signature HMAC du bundle).
                    //
                    // En cas d'échec SMTP, le service logge l'erreur mais ne la
                    // propage pas : l'utilisateur peut demander un renvoi depuis
                    // la page "vérifie ta boîte mail".
                    $this->emailVerificationService->sendVerificationEmail($user, $intentForLink);

                    // ── Carryover du nom affiché (display_name) ─────────────────
                    //
                    // Si l'utilisateur a saisi un nom affiché / nom de scène à l'inscription
                    // (champ facultatif), on le mémorise en session matching AVANT de rediriger.
                    // L'onboarding (étape 1) le pré-remplira automatiquement.
                    //
                    // Artistes seulement : une inscription « Structure » n'a ni nom de
                    // scène ni onboarding artiste (RegisterDTO force d'ailleurs
                    // displayName à null pour ce choix).
                    //
                    // La manipulation de session est ENTIÈREMENT déléguée au service dédié
                    // (prefillDisplayName) : le contrôleur ne connaît ni la clé de session
                    // ni la forme du tableau (cf. CLAUDE.md §12). Le service préserve les
                    // autres données matching déjà présentes (cas artiste venu de la home).
                    if (!$isStructureSignup && $dto->displayName !== null) {
                        $this->matchingFormSession->prefillDisplayName(
                            $request->getSession(),
                            $dto->displayName
                        );
                    }

                    // Stocke l'email en session pour pré-remplir la page "vérifie ta boîte"
                    // et pour le formulaire de renvoi, avec le choix fait à l'inscription :
                    // « Structure » écrit cette page en « vous », « Artiste » en « tu »
                    // (décision de Gaëlle du 19/12/2026, ADR-0046). Chaque inscription
                    // remplace l'adresse et le choix précédents.
                    // Le compte créé est retenu aussi : dans CE navigateur, son lien de
                    // confirmation connecte directement ; ailleurs, il demande le mot de
                    // passe qui vient d'être choisi (décision de Gaëlle du 29/12/2026,
                    // ADR-0043, voir verifyEmail()).
                    $this->pendingVerificationSession->rememberSignup(
                        $request->getSession(),
                        $user,
                        $dto->profileType,
                    );

                    // On redirige vers la page "vérifie ta boîte mail" plutôt que vers /login.
                    // L'utilisateur doit confirmer son email AVANT de pouvoir se connecter.
                    return $this->redirectToRoute('app_check_email');
                }
            }
        }

        return $this->renderRegister($error, $profileType);
    }

    /**
     * Affiche la page d'inscription. Les deux affichages de register() (jeton CSRF
     * invalide et affichage final) passent par ici, pour fournir TOUJOURS les deux
     * variables du gabarit : Twig est en strict_variables en test, une variable
     * oubliée ferait planter la page.
     *
     * @param string|null       $error       message d'erreur à afficher, ou null
     * @param SignupProfileType $profileType choix présélectionné (« Artiste » ou « Structure »)
     */
    private function renderRegister(?string $error, SignupProfileType $profileType): Response
    {
        return $this->render('auth/register.html.twig', [
            'error'       => $error,
            // Valeur technique du choix : 'artiste' ou 'organisation' (libellé « Structure »).
            // Le gabarit s'en sert pour le champ caché profile_type, le lien Google
            // (?profil=organisation) et le champ « Nom affiché » (artistes seulement).
            'profileType' => $profileType->value,
        ]);
    }

    // ─── Route : /verifier-email/confirmation ─────────────────────────────────

    /**
     * Page de confirmation de l'adresse email : deux états, selon la session.
     *
     *   1. Adresse connue (PendingVerificationSessionService) : la personne vient de
     *      s'inscrire, ou de cliquer sur un vrai lien expiré (reçu à cette adresse),
     *      dans ce navigateur. La page affiche l'adresse et un bouton « Renvoyer
     *      l'email de confirmation ».
     *
     *   2. Adresse inconnue (session vide) : la personne arrive d'un autre appareil,
     *      après l'expiration de sa session, depuis le message de refus de la page de
     *      connexion, ou par un lien trafiqué (qui ne pose jamais l'adresse d'un
     *      compte en session, voir verifyEmail()). La page affiche un champ pour
     *      saisir l'adresse.
     *
     * Pronom (décision de Gaëlle du 19/12/2026, ADR-0046) : « vous » après une
     * inscription « Structure » dans ce navigateur, « tu » après une inscription
     * « Artiste », formulation neutre sinon (état 2, ou lien expiré d'une autre
     * adresse). Il ne vient jamais du compte d'une adresse : voir
     * PendingVerificationSessionService.
     *
     * Avant, l'état 2 redirigeait vers /register… où l'adresse était « déjà
     * utilisée » : la personne ne pouvait plus confirmer son compte sans l'aide
     * de l'équipe.
     *
     * Sécurité : accessible sans connexion (PUBLIC_ACCESS dans security.yaml).
     * Le champ de l'état 2 ne révèle rien sur les comptes : resendVerificationEmail()
     * répond exactement pareil, quelle que soit l'adresse saisie.
     */
    #[Route('/verifier-email/confirmation', name: 'app_check_email')]
    public function checkEmail(Request $request): Response
    {
        // Adresse posée en session par register() (inscription) ou par verifyEmail()
        // (clic sur un vrai lien expiré ; jamais par un lien trafiqué).
        $session = $request->getSession();

        return $this->render('auth/check_email.html.twig', [
            // null → le gabarit affiche le champ de saisie (état 2)
            'email'         => $this->pendingVerificationSession->email($session),
            // 'vous', 'tu' ou null (formulation neutre)
            'voice'         => $this->pendingVerificationSession->voice($session),
            // Durée de validité du lien (« 24 heures »), la même que dans l'email
            'link_validity' => EmailVerificationService::LINK_VALIDITY_LABEL,
        ]);
    }

    // ─── Route : /verifier-email ──────────────────────────────────────────────

    /**
     * Route de vérification d'email — appelée quand quelqu'un ouvre le lien reçu.
     *
     * ── Ce que prouve le lien (décision de Gaëlle du 29/12/2026, ADR-0043) ──────
     * Le lien prouve l'accès à la boîte mail. Il ne prouve pas le choix du mot de
     * passe : n'importe qui peut s'inscrire avec l'adresse d'une autre personne et un
     * mot de passe de son choix. Avant le 29/12/2026, un lien valable confirmait
     * l'adresse ET connectait la personne qui l'ouvrait : la vraie propriétaire de
     * l'adresse entrait dans un compte qui gardait le mot de passe du créateur, et
     * celui-ci pouvait s'y connecter à son tour (messages, candidatures, notes de
     * Mon atelier, coordonnées de versement).
     *
     * Les quatre cas, une fois le compte retrouvé par l'identifiant du lien :
     *   1. Lien valable, adresse pas encore confirmée, NAVIGATEUR DE L'INSCRIPTION
     *      (PendingVerificationSessionService::isSignupBrowserFor()) : la personne
     *      qui ouvre le lien est celle qui a choisi le mot de passe. Adresse
     *      confirmée et connexion directe, comme avant.
     *   2. Lien valable, adresse pas encore confirmée, AILLEURS (autre navigateur,
     *      autre appareil, ou session expirée depuis l'inscription) : une page
     *      demande le mot de passe choisi à l'inscription (askRegistrationPassword()).
     *      Bon mot de passe : adresse confirmée et connexion. Sinon, rien ne change.
     *      La page propose « Mot de passe oublié », dont le lien remplace le mot de
     *      passe et confirme l'adresse (PasswordResetService::resetPassword()). Tant
     *      que rien de tout ça n'est fait, le compte reste fermé à tout le monde,
     *      Google compris (UserChecker).
     *   3. Lien valable, adresse DÉJÀ confirmée : le lien ne connecte plus personne.
     *      Page de connexion, avec le même message que pour un lien trafiqué.
     *   4. Lien refusé (trafiqué, expiré, adresse changée depuis l'envoi) : comme
     *      avant (refuseLink()). L'adresse du compte n'est gardée pour la page de
     *      confirmation que pour un vrai lien expiré (28/12/2026, ADR-0043).
     *
     * Après une confirmation (cas 1 et 2), confirmAndLogIn() choisit la redirection
     * (inscription « Structure » → /structure/register, ADR-0046 ; intention
     * matching → accueil, ADR-0033 ; sinon PostLoginRedirectResolver).
     *
     * ── Ce que les réponses ne disent pas (ADR-0046, point 11) ──────────────────
     * Les pages des cas 2 à 4 sont neutres (ni « tu » ni « vous ») et les mêmes pour
     * un compte artiste et un compte structure. La page du mot de passe ne montre
     * pas l'adresse. Le cas 3 répond comme un lien trafiqué : la réponse ne dit pas
     * si le lien était valable. Et le créateur qui essaie de se connecter reçoit,
     * tant que l'adresse n'est pas confirmée, le même refus qu'avant le clic de la
     * propriétaire : il ne peut pas savoir qu'elle a ouvert le lien.
     *
     * GET : clic sur le lien. POST : formulaire du mot de passe (cas 2), envoyé à la
     * même adresse signée. Le lien est contrôlé de nouveau à chaque requête.
     *
     * L'URL signée contient les paramètres : ?expires=…&id=…&signature=…&token=…
     * (plus intent=matching pour une inscription venue du matching, ADR-0033).
     * Le bundle les lit dans la partie après le « ? » de l'adresse, en GET comme en
     * POST.
     *
     * ── Lot 2 (à venir) ───────────────────────────────────────────────────────
     * Quand le module Onboarding sera implémenté (Lot 2), la redirection finale
     * devra pointer vers la route d'onboarding si l'utilisateur n'a pas encore
     * complété son profil. Le gating se fera probablement dans un EventListener
     * sur KernelEvents::REQUEST (ou dans le dashboard lui-même), pas ici.
     */
    #[Route('/verifier-email', name: 'app_verify_email', methods: ['GET', 'POST'])]
    public function verifyEmail(Request $request): Response
    {
        // ── Identifier l'utilisateur depuis le paramètre "id" dans l'URL ──────
        //
        // Le bundle SymfonyCasts inclut l'id de l'utilisateur dans l'URL signée.
        // On le récupère ici pour charger l'entité User correspondante.
        // Si l'id est absent ou invalide → on ne peut pas valider → /register.
        //
        // Formulations NEUTRES (ni « tu » ni « vous ») sur tout ce parcours : rien ne
        // prouve qui ouvre le lien, et le pronom ne doit rien dire du compte visé
        // (décision de Gaëlle du 19/12/2026, ADR-0046).
        $userId = $request->query->get('id');

        if ($userId === null) {
            // URL malformée (pas générée par notre bundle, ou coupée en route) → retour
            // à l'inscription. Si le compte existe, la page de connexion propose un
            // nouveau lien (refus d'un compte non confirmé, ADR-0043).
            $this->addFlash('error', 'Lien de confirmation invalide. Si le compte existe déjà, un nouveau lien peut être demandé depuis la page de connexion.');
            return $this->redirectToRoute('app_register');
        }

        // Charge l'utilisateur par son id
        $user = $this->userRepository->find((int) $userId);

        if ($user === null) {
            // L'utilisateur a peut-être supprimé son compte entre-temps
            $this->addFlash('error', 'Ce compte n\'existe plus. Une nouvelle inscription est possible ci-dessous.');
            return $this->redirectToRoute('app_register');
        }

        // ── Adresse déjà confirmée, et quelqu'un est connecté dans ce navigateur ──
        //
        // Cas typique : la personne reclique son lien alors qu'elle est déjà dans son
        // compte. On la renvoie au tableau de bord, sans rien contrôler de plus (rien
        // ne change, personne n'est connecté par le lien).
        // Neutre : le compte connecté n'est pas forcément celui du lien.
        if ($user->isVerified() && $this->getUser() !== null) {
            $this->addFlash('success', 'Cette adresse email est déjà confirmée.');
            return $this->redirectToRoute('app_dashboard');
        }

        // ── Contrôle du lien (signature, date, adresse), sans rien changer ────
        //
        // SÉCURITÉ : on ne confirme et ne connecte JAMAIS sans avoir validé la
        // signature HMAC. Le POST du formulaire du mot de passe repasse par ici :
        // un lien trafiqué ne confirme rien, même avec le bon mot de passe.
        try {
            $this->emailVerificationService->validateLink($request, $user);
        } catch (VerifyEmailExceptionInterface $e) {
            // Cas 4 : lien refusé.
            return $this->refuseLink($request, $user, $e);
        }

        // ── Cas 3 : lien valable, adresse déjà confirmée ──────────────────────
        //
        // Avant le 29/12/2026, ce lien connectait la personne, même des jours plus
        // tard tant qu'il était valable (24 heures), dans n'importe quel navigateur.
        // Maintenant, il ne reste qu'à se connecter : même réponse qu'un lien trafiqué.
        if ($user->isVerified()) {
            return $this->redirectToLoginAsAlreadyConfirmed();
        }

        // ── Cas 1 : navigateur de l'inscription → confirmation et connexion ────
        if ($this->pendingVerificationSession->isSignupBrowserFor($request->getSession(), $user)) {
            return $this->confirmAndLogIn($request, $user);
        }

        // ── Cas 2 : ailleurs → le mot de passe choisi à l'inscription ─────────
        return $this->askRegistrationPassword($request, $user);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // MÉTHODES PRIVÉES de verifyEmail()
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Cas 4 de verifyEmail() : lien refusé par EmailVerificationService::validateLink()
     * (trafiqué ou abîmé, expiré, ou envoyé à une ancienne adresse du compte). Rien
     * ne change au compte, personne n'est connecté.
     *
     * @param VerifyEmailExceptionInterface $failure la raison du refus, donnée par le bundle
     */
    private function refuseLink(Request $request, User $user, VerifyEmailExceptionInterface $failure): Response
    {
        // Le bundle lève différentes exceptions selon le problème (ordre des
        // contrôles : voir EmailVerificationService::isGenuineExpiredLink()) :
        //   - InvalidSignatureException   → URL falsifiée ou abîmée
        //   - ExpiredSignatureException   → lien expiré (> 24 heures)
        //   - WrongEmailVerifyException   → email changé depuis l'envoi
        //
        // getReason() retourne un message en anglais (interne) : il part dans les
        // journaux, et la page affiche notre propre message en français.
        $this->logger->info('Lien de confirmation refusé', [
            'user_id' => $user->getId(),
            'reason'  => $failure->getReason(),
        ]);

        // Compte déjà confirmé : pas de connexion sans preuve, il reste à se
        // connecter normalement. Plutôt que de renvoyer vers /register (le compte
        // existe déjà).
        if ($user->isVerified()) {
            return $this->redirectToLoginAsAlreadyConfirmed();
        }

        // Même message dans tous les cas, neutre : rien ne prouve qui ouvre le
        // lien, et le message ne dit rien du compte. Il convient aux deux états
        // de la page d'arrivée (bouton « Renvoyer » ou champ de saisie).
        $this->addFlash(
            'error',
            'Le lien de confirmation est invalide ou a expiré. Un nouveau lien peut être demandé avec le bouton ci-dessous.'
        );

        // ── L'adresse du compte, seulement pour un VRAI lien expiré ─────────
        //
        // Vrai lien expiré : signé par la plateforme et envoyé à l'adresse
        // actuelle du compte. La personne l'a reçu dans cette boîte : on garde
        // l'adresse en session pour le bouton « Renvoyer », et la page l'affiche.
        // Le choix d'inscription n'est gardé que s'il concerne déjà cette adresse
        // dans ce navigateur : sinon la page reste neutre
        // (PendingVerificationSessionService). Le compte n'est pas marqué comme
        // créé dans ce navigateur pour autant : le nouveau lien, ouvert ici,
        // demandera le mot de passe, sauf si ce navigateur a fait l'inscription.
        //
        // Tout autre refus (lien trafiqué, adresse changée depuis l'envoi) : RIEN
        // du compte en session. Avant le 28/12/2026, l'adresse y était gardée dans
        // tous les cas : avec /verifier-email?id=<numéro> et une fausse signature,
        // n'importe qui lisait l'adresse de chaque compte pas encore confirmé (les
        // numéros se suivent). Règle de Gaëlle : l'adresse d'un membre n'est jamais
        // montrée à un autre membre. La session n'est pas touchée non plus : si ce
        // navigateur s'est inscrit, la page garde l'adresse et le pronom de CETTE
        // inscription ; sinon, elle affiche le champ vide, en formulation neutre.
        if ($this->emailVerificationService->isGenuineExpiredLink($failure, $request, $user)) {
            $this->pendingVerificationSession->rememberAddressFromLink($request->getSession(), $user->getEmail());
        }

        // Redirige vers la page de confirmation pour proposer un nouveau lien.
        // NE PAS connecter l'utilisateur ici : le lien n'est pas valable.
        return $this->redirectToRoute('app_check_email');
    }

    /**
     * Page de connexion, avec un message neutre : le compte est déjà confirmé.
     *
     * Même réponse pour un lien valable (cas 3 de verifyEmail()) et pour un lien
     * refusé (cas 4) d'un compte confirmé : la réponse ne dit pas si le lien était
     * valable. Neutre : rien ne prouve qui lit ce message.
     */
    private function redirectToLoginAsAlreadyConfirmed(): Response
    {
        $this->addFlash('info', 'Ce compte est déjà confirmé. Il ne reste plus qu\'à se connecter.');

        return $this->redirectToRoute('app_login');
    }

    /**
     * Cas 2 de verifyEmail() : lien valable ouvert ailleurs que dans le navigateur
     * de l'inscription. On demande le mot de passe choisi à l'inscription.
     *
     * GET (clic sur le lien) : la page, champ vide.
     * POST (formulaire de cette page, envoyé à la même adresse signée, déjà
     * contrôlée par verifyEmail()) : jeton CSRF, limite d'essais, puis mot de passe.
     *   - bon mot de passe : adresse confirmée et connexion (confirmAndLogIn()) ;
     *   - sinon : la même page, avec un message. Le compte ne change pas.
     *
     * Pourquoi le mot de passe suffit : celui qui s'inscrit avec l'adresse d'une
     * autre personne a choisi ce mot de passe, mais ne reçoit pas le lien ; la
     * propriétaire de l'adresse reçoit le lien, mais ne connaît pas ce mot de passe.
     * Seule la personne qui a les deux (la même personne, sur un autre appareil)
     * confirme ici. La propriétaire passe par « Mot de passe oublié », qui remplace
     * le mot de passe du créateur.
     *
     * Limite d'essais : 5 par compte en 15 minutes (verify_email_password_limiter,
     * framework.yaml), comme la connexion (login_throttling). Le compteur suit le
     * compte, pas l'adresse IP : changer d'appareil ne donne pas de nouveaux essais.
     */
    private function askRegistrationPassword(Request $request, User $user): Response
    {
        // ── Premier affichage : clic sur le lien ──────────────────────────────
        if (!$request->isMethod('POST')) {
            return $this->renderPasswordStep(null);
        }

        // ── Jeton CSRF ─────────────────────────────────────────────────────────
        // Empêche un autre site d'envoyer ce formulaire à l'insu de la personne.
        // all() plutôt que getString() : une valeur envoyée en tableau ne doit pas
        // faire planter la page (erreur 400), seulement être refusée.
        $fields    = $request->request->all();
        $csrfToken = $fields['_csrf_token'] ?? null;
        if (!is_string($csrfToken) || !$this->isCsrfTokenValid(self::PASSWORD_STEP_CSRF_ID, $csrfToken)) {
            return $this->renderPasswordStep('La page a expiré. Merci de saisir de nouveau le mot de passe.');
        }

        // ── Limite d'essais, AVANT de regarder le mot de passe ────────────────
        // Le compteur est consommé à chaque envoi, bon ou mauvais mot de passe :
        // après un bon mot de passe, l'adresse est confirmée et la page ne
        // s'affiche plus pour ce compte.
        $limit = $this->verifyEmailPasswordLimiter->create((string) $user->getId())->consume(1);

        if (!$limit->isAccepted()) {
            $minutes = max(1, (int) ceil(($limit->getRetryAfter()->getTimestamp() - time()) / 60));

            // Log de sécurité : quelqu'un essaie des mots de passe sur ce compte.
            $this->logger->warning('Limite d\'essais du mot de passe de confirmation atteinte', [
                'user_id' => $user->getId(),
            ]);

            return $this->renderPasswordStep(sprintf(
                'Trop d\'essais. Merci d\'attendre %d minute%s avant de réessayer, ou de passer par « Mot de passe oublié ».',
                $minutes,
                $minutes > 1 ? 's' : ''
            ));
        }

        // ── Le mot de passe choisi à l'inscription ────────────────────────────
        // Tel quel, sans trim() : un espace peut faire partie du mot de passe.
        $password = $fields['password'] ?? '';
        if (!is_string($password) || !$this->emailVerificationService->isRegistrationPassword($user, $password)) {
            $this->logger->info('Mot de passe refusé à la confirmation de l\'adresse', [
                'user_id' => $user->getId(),
            ]);

            return $this->renderPasswordStep('Ce mot de passe ne correspond pas à celui choisi à l\'inscription.');
        }

        return $this->confirmAndLogIn($request, $user);
    }

    /**
     * Affiche la page qui demande le mot de passe (auth/verify_email_password.html.twig).
     *
     * Toujours la même page, quel que soit le compte : formulation neutre, ni
     * adresse ni type de compte (ADR-0046, point 11). Le formulaire repart vers la
     * même adresse signée (lue par le gabarit dans app.request.requestUri).
     *
     * @param string|null $error message à afficher (mauvais mot de passe, trop
     *                           d'essais, page expirée), ou null au premier affichage
     */
    private function renderPasswordStep(?string $error): Response
    {
        return $this->render('auth/verify_email_password.html.twig', [
            'error'         => $error,
            // Intention du jeton CSRF, la même que celle contrôlée au POST
            'csrf_token_id' => self::PASSWORD_STEP_CSRF_ID,
        ]);
    }

    /**
     * Cas 1 et 2 de verifyEmail() : confirme l'adresse, connecte la personne et
     * choisit la page d'arrivée.
     *
     * À n'appeler qu'après un lien validé ET une preuve que la personne a choisi le
     * mot de passe du compte (navigateur de l'inscription, ou mot de passe retapé).
     */
    private function confirmAndLogIn(Request $request, User $user): Response
    {
        // IMPORTANT : confirmAddress() enregistre (flush) AVANT Security::login()
        // ci-dessous. C'est indispensable car UserChecker::checkPreAuth(), appelé
        // par login(), vérifie isVerified : si on appelait login() avant le flush(),
        // le checker lirait encore isVerified=false et bloquerait la connexion.
        $this->emailVerificationService->confirmAddress($user);

        $this->addFlash('success', 'Adresse email confirmée. Bienvenue sur Bazaart !');

        // On vide la session de confirmation : le compte est maintenant actif
        // (adresse, choix d'inscription et marque du compte créé ici).
        $this->pendingVerificationSession->forget($request->getSession());

        // ── Connexion programmatique sur le firewall 'main' ───────────────────
        //
        // Security::login() est l'API officielle Symfony 6.2+ pour l'authentification
        // programmatique. Elle :
        //   1. Crée un token pour le firewall spécifié
        //   2. Stocke le token dans la session (TokenStorage)
        //   3. Déclenche l'événement SecurityEvents::INTERACTIVE_LOGIN
        //   4. Régénère l'id de session (protection contre la fixation de session)
        //
        // Signature complète de Security::login() :
        //   login(UserInterface $user, ?string $authenticatorName, ?string $firewallName, ...)
        //
        // Pourquoi on passe 'security.authenticator.form_login.main' ?
        //
        // Notre firewall 'main' déclare DEUX authenticators :
        //   - form_login     (formulaire email/mot de passe)
        //   - GoogleAuthenticator (custom_authenticators)
        //
        // Si $authenticatorName = null, Symfony lève une LogicException car il ne sait
        // pas lequel choisir ("Too many authenticators were found for the firewall").
        // On doit donc lui indiquer lequel utiliser.
        //
        // On choisit 'security.authenticator.form_login.main' car :
        //   1. C'est l'authenticator "natif" pour les connexions par email/mot de passe.
        //   2. Security::login() ne re-vérifie PAS les credentials quand on lui passe
        //      directement un UserInterface — il crée juste le token de session.
        //      La preuve vient d'ici : lien validé, plus navigateur de l'inscription
        //      ou mot de passe retapé.
        //   3. GoogleAuthenticator serait incorrect sémantiquement (pas de token OAuth ici).
        //
        // C'est le service ID auto-généré par Symfony pour le form_login du firewall 'main'.
        // Format : security.authenticator.form_login.<nom_du_firewall>
        $loginResponse = $this->security->login($user, 'security.authenticator.form_login.main', 'main');

        // ── Redirection post-vérification email ──────────────────────────────
        //
        // resolveRedirectAfterVerification() passe AVANT toute autre logique :
        //   1. ADR-0046 (D1) : « Structure » choisi à l'inscription, demande pas encore
        //      envoyée → /structure/register. Le choix est en base : cela marche aussi
        //      quand le lien est ouvert dans un autre navigateur ;
        //   2. ADR-0046 : un compte sans droit au matching (structure, demande de
        //      structure) n'est jamais envoyé vers le formulaire de matching ;
        //   3. ADR-0033 (RÉVISION) : intention portée par le LIEN cliqué
        //      (?intent=matching dans l'URL signée). Si la personne confirme son
        //      email depuis un AUTRE appareil que celui de l'inscription, la session
        //      de CET appareil ne contient aucun signal matching. L'intention voyage
        //      dans le LIEN lui-même : elle est donc disponible ICI, quel que soit
        //      l'appareil (le formulaire du mot de passe repart vers la même adresse
        //      signée, intention comprise).
        // ATTENTION : ce contrôle doit précéder l'usage de $loginResponse. Celle-ci
        // est produite par LoginSuccessHandler (PostLoginRedirectResolver), qui ne
        // connaît PAS le paramètre ?intent= de cette requête (il ne lit que la
        // session) : $loginResponse est quasi systématiquement non nulle.
        $verificationRedirect = $this->resolveRedirectAfterVerification($request, $user);
        if ($verificationRedirect !== null) {
            return $verificationRedirect;
        }

        // Sinon, on retombe sur le comportement CENTRALISÉ de LoginSuccessHandler
        // (déclaré dans security.yaml → firewalls.main.form_login.success_handler), qui
        // délègue à PostLoginRedirectResolver, seule source de l'ordre des redirections
        // après connexion (ADR-0046) :
        //   0. demande de compte structure à envoyer → /structure/register
        //   1. données matching en session (compte qui a droit au matching) → accueil
        //   2. page demandée avant la connexion, si elle est sur ce site
        //   3. admin → tableau de bord admin ; 4. espace projets → vue des projets
        //   5. structure validée → /structure/dashboard ; 6. défaut → /dashboard
        //
        // security->login() déclenche ce handler et renvoie SA réponse : $loginResponse
        // est donc TOUJOURS non nulle ici (repli défensif conservé au cas où).
        return $loginResponse ?? $this->redirectToRoute('app_dashboard');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // MÉTHODE PRIVÉE : redirection juste après la confirmation d'email
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Décide où envoyer la personne juste après la confirmation de son email, avant
     * la réponse générale de connexion ($loginResponse). Appelée par confirmAndLogIn(),
     * dans le navigateur de l'inscription comme après le mot de passe retapé ailleurs.
     * (Avant le 29/12/2026, elle servait aussi au second clic sur un lien déjà
     * utilisé : ce clic ne connecte plus personne, voir verifyEmail(), cas 3.)
     *
     * Appelée APRÈS Security::login() : le token est déjà posé, donc isGranted()
     * répond pour ce compte.
     *
     * ORDRE DE PRIORITÉ :
     *   0. ADR-0046 (D1) : « Structure » choisi à l'inscription et demande pas encore
     *      envoyée → /structure/register. Le choix est en base
     *      (User::$structureRequestedAt) : cela marche aussi quand le lien est ouvert
     *      dans un autre navigateur. Le voter écarte un compte qui aurait aussi
     *      ROLE_ARTIST ou ROLE_STRUCTURE (un admin, par exemple).
     *   0 bis. ADR-0046 : un compte sans droit au matching (structure validée,
     *      demande de compte structure envoyée ou refusée) n'est jamais envoyé vers
     *      le formulaire de matching, qui lui donnerait ROLE_ARTIST : on rend null,
     *      et l'appelant suit la réponse de connexion ($loginResponse).
     *   1. ADR-0033 : intention portée par le LIEN cliqué (?intent=matching dans
     *      l'URL signée). Valable sur n'importe quel appareil : survit à un clic
     *      effectué depuis un autre appareil que celui de l'inscription.
     *   2. Repli sur les anciens signaux de SESSION (intent en session + données
     *      matching en session). Ne fonctionne QUE si la confirmation se fait sur
     *      le MÊME appareil/navigateur que l'inscription : c'est justement la
     *      limite que l'ADR-0033 corrige côté lien. Conservé uniquement pour la
     *      compatibilité avec des liens envoyés juste avant ce changement : ces
     *      anciens liens n'étaient valables qu'1 heure, ce repli est donc sans objet
     *      depuis. Les liens envoyés aujourd'hui valent 24 heures (ADR-0043) et
     *      portent déjà l'intention (priorité 1).
     *
     * Dans les cas 0 et 0 bis, l'intention d'inscription est effacée de la session :
     * elle ne doit ressortir nulle part (renvoi d'email, clic suivant).
     *
     * @param User $user le compte qui vient de confirmer son email (et d'être connecté)
     *
     * @return Response|null Réponse de redirection si l'un des cas s'applique, sinon
     *                        null (l'appelant applique alors son propre repli :
     *                        $loginResponse ?? dashboard).
     */
    private function resolveRedirectAfterVerification(Request $request, User $user): ?Response
    {
        $session = $request->getSession();

        // 0. ADR-0046 (D1) : « Structure » choisi à l'inscription → formulaire structure.
        if ($user->isAwaitingStructureApplication() && $this->isGranted(StructureVoter::STRUCTURE_PENDING)) {
            $session->remove(self::SESSION_INTENT_KEY);

            return $this->redirectToRoute('app_structure_register');
        }

        // 0 bis. Le matching n'est proposé qu'aux comptes qui y ont droit (MatchingVoter).
        if (!$this->isGranted(MatchingVoter::MATCHING_FORM)) {
            $session->remove(self::SESSION_INTENT_KEY);

            return null;
        }

        // 1. LIEN (paramètre signé, inclus dans la signature HMAC : infalsifiable
        //    sans invalider le lien).
        if ($request->query->get('intent') === 'matching') {
            return $this->redirectToRoute('app_home', ['_fragment' => 'swipe-section']);
        }

        // 2. Repli (compatibilité) : anciens signaux de SESSION.
        $sessionIntent   = $session->get(self::SESSION_INTENT_KEY);
        $hasMatchingData = $this->matchingFormSession->hasSessionData($session);

        if ($sessionIntent === 'matching' || $sessionIntent === 'artist' || $hasMatchingData) {
            // On nettoie l'intent (les données matching elles-mêmes sont lues par la
            // home, pas ici : on ne les supprime donc pas à ce stade).
            $session->remove(self::SESSION_INTENT_KEY);

            return $this->redirectToRoute('app_home', ['_fragment' => 'swipe-section']);
        }

        return null;
    }

    // ─── Route : /verifier-email/renvoyer ─────────────────────────────────────

    /**
     * Renvoi de l'email de confirmation.
     *
     * Appelé par les formulaires de la page de confirmation (app_check_email) :
     *   - le bouton « Renvoyer », quand l'adresse est connue (champ caché) ;
     *   - le champ email, quand la session est vide (adresse saisie).
     *
     * ── Réponse neutre (anti-énumération des comptes) ─────────────────────────
     * Ce formulaire est public : n'importe qui peut y taper n'importe quelle
     * adresse. La réponse doit donc être EXACTEMENT la même que l'adresse
     * corresponde à un compte non confirmé (on envoie l'email), à un compte déjà
     * confirmé ou à aucun compte (on n'envoie rien) : même message, même page
     * d'arrivée, même session. Sinon, il suffirait de comparer les réponses pour
     * savoir quelles adresses ont un compte sur Bazaart.
     * Avant cette correction, les cas « adresse inconnue » et « compte déjà
     * confirmé » redirigeaient vers /login avec un autre message : la différence
     * se voyait.
     *
     * ── Rate limiting ─────────────────────────────────────────────────────────
     * 3 renvois / 10 min / adresse, quelle que soit sa casse (verify_email_limiter,
     * framework.yaml).
     * Le compteur est consommé AVANT de chercher le compte : la limite s'applique
     * à toutes les adresses de la même façon, ce qui garde la réponse neutre.
     *
     * Toutes les issues (succès, erreur, limite atteinte) ramènent sur la page de
     * confirmation : la personne peut corriger son adresse et réessayer. Avant,
     * les erreurs renvoyaient vers /register, où l'adresse était « déjà utilisée ».
     *
     * ── Pronom des messages (décision de Gaëlle du 19/12/2026, ADR-0046) ───────
     * « Vous » ou « tu » seulement pour l'adresse de l'inscription faite dans ce
     * navigateur, à la casse près (PendingVerificationSessionService::voice(),
     * ADR-0045), formulation neutre pour toute autre adresse. Le pronom ne dépend
     * jamais du compte de l'adresse saisie : la réponse reste la même pour toutes
     * les adresses. L'email, lui, suit le compte (EmailVerificationService).
     */
    #[Route('/verifier-email/renvoyer', name: 'app_resend_verify_email', methods: ['POST'])]
    public function resendVerificationEmail(Request $request): Response
    {
        $session = $request->getSession();

        // ── Validation CSRF ───────────────────────────────────────────────────
        // Même protection que sur le formulaire /register : empêche une soumission
        // externe de déclencher des renvois d'emails à l'insu de l'utilisateur.
        // (Adresse pas encore lue : pronom de la page que la personne a quittée.)
        if (!$this->isCsrfTokenValid('resend_verify', $request->request->get('_csrf_token'))) {
            $this->addFlash('error', self::byVoice(
                $this->pendingVerificationSession->voice($session),
                vous:    'Token de sécurité invalide. Rechargez la page et réessayez.',
                tu:      'Token de sécurité invalide. Recharge la page et réessaie.',
                neutral: 'Token de sécurité invalide. Merci de recharger la page et de réessayer.',
            ));
            return $this->redirectToRoute('app_check_email');
        }

        // ── Récupérer l'adresse ───────────────────────────────────────────────
        // Priorité au formulaire (champ caché ou adresse saisie), repli sur la session.
        //
        // trim() : un espace copié-collé avec l'adresse ne doit pas la rendre invalide.
        // Pas de mise en minuscules ici : la recherche du compte ignore déjà les
        // majuscules (UserRepository::findOneByEmailIgnoringCase(), ADR-0045).
        $email = trim($request->request->getString('email'));
        if ($email === '') {
            $email = $this->pendingVerificationSession->email($session) ?? '';
        }

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            // Neutre : une adresse mal formée n'est jamais celle de l'inscription.
            $this->addFlash('error', 'Cette adresse email n\'est pas valide. Merci de la vérifier et de réessayer.');
            return $this->redirectToRoute('app_check_email');
        }

        // « vous », « tu » ou null : seulement si c'est l'adresse de l'inscription
        // faite dans ce navigateur (cf. docblock).
        $voice = $this->pendingVerificationSession->voice($session, $email);

        // ── Rate limiting par email ────────────────────────────────────────────
        //
        // On limite par email (et non par IP) pour éviter qu'un attaquant
        // spamme la boîte d'un utilisateur en changeant d'IP.
        // 3 renvois / 10 min est suffisamment généreux pour une utilisation normale.
        //
        // Clé en minuscules (ADR-0045) : le compte est retrouvé quelle que soit la
        // casse tapée. Sans ça, « alice@… », « Alice@… », « ALICE@… »… auraient
        // chacune leur propre limite, soit autant de séries de 3 emails vers la
        // même boîte.
        $limiter = $this->verifyEmailLimiter->create(mb_strtolower($email));
        $limit   = $limiter->consume(1);

        if (!$limit->isAccepted()) {
            $retryAfter = $limit->getRetryAfter()->getTimestamp() - time();
            $minutes    = (int) ceil($retryAfter / 60);

            // Log de sécurité : trace les abus potentiels.
            // Un attaquant qui connaît l'email d'un utilisateur pourrait appuyer en
            // boucle sur "renvoyer" pour saturer sa boîte mail. Le log permet de le détecter.
            $this->logger->warning('Rate limit renvoi email de confirmation dépassé', [
                'email' => $email,
            ]);

            $this->addFlash('error', sprintf(
                self::byVoice(
                    $voice,
                    vous:    'Trop de demandes de renvoi. Attendez %d minute%s avant de réessayer.',
                    tu:      'Trop de demandes de renvoi. Attends %d minute%s avant de réessayer.',
                    neutral: 'Trop de demandes de renvoi. Merci d\'attendre %d minute%s avant de réessayer.',
                ),
                $minutes,
                $minutes > 1 ? 's' : ''
            ));

            return $this->redirectToRoute('app_check_email');
        }

        // ── Envoyer le lien, seulement à un compte qui attend sa confirmation ──
        //
        // ADR-0033 : on propage l'intention "matching" si elle est encore en session.
        // Elle n'y est que si la personne s'est inscrite dans ce navigateur
        // (GET /register?intent=matching) : la lire ici est donc fiable. Sur un
        // autre appareil, la session est vide et le lien part sans intention
        // (redirection par défaut vers le tableau de bord après confirmation).
        $intentForLink = $session->get(self::SESSION_INTENT_KEY) === 'matching'
            ? 'matching'
            : null;

        // Le service cherche le compte et n'envoie l'email que s'il n'est pas encore
        // confirmé. Il ne renvoie rien (void), exprès : le contrôleur ne sait pas si
        // un email est parti, il ne peut donc pas répondre différemment selon le
        // compte (cf. docblock, réponse neutre).
        $this->emailVerificationService->resendIfPending($email, $intentForLink);

        // ── Même réponse dans tous les cas (cf. docblock) ─────────────────────
        //
        // L'adresse est reprise dans le message : la personne voit tout de suite
        // une faute de frappe. Ce n'est pas une fuite : c'est l'adresse qu'elle
        // vient elle-même de saisir.
        //
        // On ne touche pas à la session : la page d'arrivée reste dans l'état où
        // la personne l'a quittée (adresse affichée ou champ de saisie). Poser
        // l'adresse en session dans certains cas seulement trahirait l'existence
        // du compte.
        $this->addFlash('success', sprintf(
            'C\'est noté : si l\'adresse %s attend encore sa confirmation, un nouveau lien vient d\'y être envoyé. '
            . self::byVoice(
                $voice,
                vous:    'Pensez à regarder dans vos spams.',
                tu:      'Pense à regarder dans tes spams.',
                neutral: 'L\'email peut arriver dans le dossier des spams.',
            ),
            $email
        ));

        return $this->redirectToRoute('app_check_email');
    }

    /**
     * Formulation d'un message de la confirmation d'adresse selon le pronom connu
     * pour ce navigateur (PendingVerificationSessionService::voice()) : « vous »
     * après une inscription « Structure », « tu » après une inscription « Artiste »,
     * neutre quand rien ne dit qui lit la page (décision de Gaëlle du 19/12/2026,
     * ADR-0046).
     */
    private static function byVoice(?string $voice, string $vous, string $tu, string $neutral): string
    {
        return match ($voice) {
            PendingVerificationSessionService::VOICE_VOUS => $vous,
            PendingVerificationSessionService::VOICE_TU   => $tu,
            default                                       => $neutral,
        };
    }
}
