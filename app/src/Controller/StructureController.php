<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\Structure\StructureApplicationData;
use App\Entity\User;
use App\Enum\StructureType;
use App\Repository\OrganizationProfileRepository;
use App\Repository\ResourceRepository;
use App\Repository\SubscriptionRepository;
use App\Security\Voter\AtelierVoter;
use App\Security\Voter\StructureVoter;
use App\Service\StructureService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * StructureController — gère les pages du parcours « Compte Structure » (ADR-0044).
 *
 * Les routes de ce controller sont protégées par security.yaml, puis par StructureVoter :
 *   - /structure/register           → ROLE_USER (tout compte connecté) + STRUCTURE_REGISTER
 *   - /structure/finalement-artiste → ROLE_USER (règle générale) + STRUCTURE_BECOME_ARTIST
 *   - /structure/dashboard          → ROLE_STRUCTURE + STRUCTURE_VIEW_DASHBOARD
 *
 * Le controller est volontairement "fin" : toute la logique métier
 * est dans StructureService, la lecture et la validation de la saisie dans
 * StructureApplicationData. Le controller ne fait qu'orchestrer :
 *   1. Récupérer les données de la requête
 *   2. Appeler le service
 *   3. Afficher le résultat (flash + redirect ou template Twig)
 */
#[Route('/structure', name: 'app_structure_')]
class StructureController extends AbstractController
{
    public function __construct(
        private readonly StructureService $structureService,
        private readonly OrganizationProfileRepository $orgRepository,
        private readonly ResourceRepository $resourceRepository,
        // Reconnexion après « Je suis finalement artiste » (les rôles changent).
        private readonly Security $security,
        // Avertissement d'abonnement Stripe en cours sur la page de demande (D7).
        private readonly SubscriptionRepository $subscriptionRepository,
    ) {}

    // ─────────────────────────────────────────────────────────────────────────
    // PAGE DE DEMANDE — /structure/register
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Demande de compte structure (ADR-0044) : premier envoi, renvoi après refus,
     * et écran d'état de la demande.
     *
     * GET  → selon l'état de la demande (OrganizationProfile::getStructureApplicationStatus()) :
     *          - aucune demande ('to_send' ou rien) : formulaire vide ou prérempli ;
     *          - 'pending' : écran « Demande envoyée », sans formulaire ;
     *          - 'rejected' : écran « Demande refusée » puis formulaire prérempli.
     *        Une structure déjà validée est renvoyée vers son espace.
     * POST → lecture (StructureApplicationData::fromRequest()), validation, puis
     *        StructureService::applyAsStructure(). En cas d'erreur, le formulaire est
     *        réaffiché avec le code 422, les messages et les saisies.
     *
     * La page reste ouverte aux artistes (D7) : ils voient un avertissement et doivent
     * cocher la case de conversion, puisque la validation leur retirera ROLE_ARTIST.
     *
     * Variables du gabarit structure/register.html.twig (Twig est en strict_variables
     * en test : toutes sont TOUJOURS passées) :
     *   - orgProfile            : ?OrganizationProfile, la demande existante (ou null) ;
     *   - applicationStatus     : 'pending', 'rejected' ou null (pas de demande envoyée) ;
     *   - requestStatus         : User::getStructureRequestStatus() : 'to_send',
     *                             'pending', 'rejected' ou null ;
     *   - form                  : StructureApplicationData, saisie à réafficher ;
     *   - errors                : list<string>, messages de validation (vide en GET) ;
     *   - structureTypes        : list<StructureType>, options de la liste « Type » ;
     *   - showConversionWarning : bool, compte artiste (avertissement + case à cocher) ;
     *   - hasActiveSubscription : bool, abonnement Stripe en cours (avertissement) ;
     *   - canBecomeArtist       : bool, bouton « Je suis finalement artiste ».
     */
    #[Route('/register', name: 'register', methods: ['GET', 'POST'])]
    public function register(Request $request): Response
    {
        // Tout compte connecté peut demander un compte structure (security.yaml exige
        // déjà ROLE_USER) ; la règle est dans le voter.
        $this->denyAccessUnlessGranted(StructureVoter::STRUCTURE_REGISTER);

        /** @var User $user */
        $user = $this->getUser();

        // Le profil est normalement chargé avec le compte (relation inverse OneToOne) ;
        // le repository sert de filet.
        $orgProfile = $user->getOrganizationProfile() ?? $this->orgRepository->findByUser($user);

        // ── Structure déjà validée : rien à demander, direction son espace ────
        if ($orgProfile !== null && $orgProfile->isStructurePartner()) {
            return $this->redirectToRoute('app_structure_dashboard');
        }

        // État de la demande : 'pending', 'rejected' ou null ('approved' est écarté
        // juste au-dessus). Une seule source : l'entité, plus de calcul ici.
        $applicationStatus = $orgProfile?->getStructureApplicationStatus();

        // D7 : un compte qui a « Mon atelier » doit cocher la case de conversion. Pas un
        // admin : il garde ses rôles stockés à la validation (StructureService::activateStructure()).
        $requiresConsent = $this->isGranted(AtelierVoter::ACCESS) && !$this->isGranted('ROLE_ADMIN');

        // Choix par défaut (question ouverte d'ADR-0044) : la validation ne résilie pas
        // un abonnement Stripe en cours, l'avertissement le dit. SubscriptionChecker::isSubscribed()
        // ne convient pas : il compte aussi l'essai gratuit et l'admin, qui ne sont pas facturés.
        $hasActiveSubscription = $requiresConsent
            && $this->subscriptionRepository->findActiveByUser($user) !== null;

        // En GET (et après un envoi réussi), le formulaire est prérempli depuis la
        // demande existante. La case de conversion n'est jamais précochée.
        $form = StructureApplicationData::fromProfile($orgProfile);
        $errors = [];

        if ($request->isMethod('POST')) {
            // Demande déjà en cours d'examen : on ne la modifie pas pendant que l'équipe
            // la lit (le formulaire n'est pas affiché dans cet état, mais un POST direct
            // reste possible). Contrôlé avant le jeton : rien n'est modifié ici.
            if ($applicationStatus === 'pending') {
                $this->addFlash('info', 'Votre demande est déjà en cours d\'examen.');

                return $this->redirectToRoute('app_structure_register');
            }

            // Vérification du jeton CSRF (identifiant 'structure_register', champ _token).
            if (!$this->isCsrfTokenValid('structure_register', $request->request->getString('_token'))) {
                $this->addFlash('error', 'Token de sécurité invalide. Veuillez rafraîchir la page et réessayer.');

                return $this->redirectToRoute('app_structure_register');
            }

            // Lecture et validation de la saisie (ADR-0044) : le service ne valide plus
            // les champs, il reçoit un StructureApplicationData déjà vérifié.
            $form = StructureApplicationData::fromRequest($request);
            $errors = $form->validate($requiresConsent);

            if ($errors === []) {
                // Le service crée ou met à jour le profil et renvoie soit le profil
                // enregistré, soit un message d'état (demande déjà en cours ou déjà
                // validée, par exemple après un double envoi).
                $result = $this->structureService->applyAsStructure($user, $form);
                if (!is_string($result)) {
                    // Le flash ne promet pas de délai : la seule mention « 48 h ouvrées »
                    // est celle de l'écran « Demande envoyée » du gabarit.
                    $this->addFlash('success', 'Votre demande a bien été envoyée. Vous recevrez un email à l\'adresse de connexion de votre compte dès qu\'une décision sera prise.');

                    // Post/Redirect/Get : le GET affiche l'écran « Demande envoyée ».
                    return $this->redirectToRoute('app_structure_register');
                }
                $errors[] = $result;
            }
        }

        return $this->render('structure/register.html.twig', [
            'orgProfile'            => $orgProfile,
            'applicationStatus'     => $applicationStatus,
            'requestStatus'         => $user->getStructureRequestStatus(),
            'form'                  => $form,
            'errors'                => $errors,
            'structureTypes'        => StructureType::cases(),
            'showConversionWarning' => $requiresConsent,
            'hasActiveSubscription' => $hasActiveSubscription,
            'canBecomeArtist'       => $this->isGranted(StructureVoter::STRUCTURE_BECOME_ARTIST),
        ], new Response(status: $errors === [] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // « JE SUIS FINALEMENT ARTISTE » — POST /structure/finalement-artiste
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * « Je suis finalement artiste » (ADR-0044, D5) : le compte devient un compte artiste.
     *
     * Proposé à un compte « Structure » (valeur technique 'organisation') qui n'a pas
     * encore envoyé sa demande, ou dont la demande a été refusée. Refusé (403) pendant
     * l'examen d'une demande, et à un compte déjà artiste, structure ou admin
     * (StructureVoter::STRUCTURE_BECOME_ARTIST). Le voter passe AVANT le jeton CSRF :
     * un compte qui n'y a pas droit reçoit 403, jeton valide ou non.
     *
     * Le service (StructureService::revertToArtist()) donne ROLE_ARTIST et abandonne la
     * demande. Ici, on reconnecte la personne : sans cela, Symfony la déconnecterait à
     * la requête suivante (il compare les rôles de la session à ceux de la base).
     *
     * Suite : l'étape 2 de l'onboarding (profil artiste), ou le tableau de bord si
     * l'onboarding est déjà fait.
     */
    #[Route('/finalement-artiste', name: 'become_artist', methods: ['POST'])]
    public function becomeArtist(Request $request): Response
    {
        $this->denyAccessUnlessGranted(StructureVoter::STRUCTURE_BECOME_ARTIST);

        if (!$this->isCsrfTokenValid('structure_become_artist', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide. Veuillez rafraîchir la page et réessayer.');

            return $this->redirectToRoute('app_structure_register');
        }

        /** @var User $user */
        $user = $this->getUser();
        $error = $this->structureService->revertToArtist($user);
        if ($error !== null) {
            $this->addFlash('error', $error);

            return $this->redirectToRoute('app_structure_register');
        }

        // Les rôles viennent de changer : sans nouvelle connexion, Symfony déconnecterait
        // la personne à la requête suivante (il compare les rôles de la session à ceux de
        // la base). Même authentificateur que la confirmation d'email (AuthController) :
        // le pare-feu en déclare deux, il faut nommer celui du formulaire. La réponse du
        // gestionnaire de connexion est ignorée : on choisit la suite ici.
        $this->security->login($user, 'security.authenticator.form_login.main', 'main');

        // Message ajouté APRÈS login() : la session est migrée à la connexion (nouvel
        // identifiant, mêmes attributs), le message survit donc jusqu'à la page suivante.
        // « tu » : la personne est désormais artiste.
        $this->addFlash('success', 'Ton compte est maintenant un compte artiste. Complète ton profil pour recevoir des opportunités qui te correspondent.');

        return $this->redirectToRoute($user->isOnboardingCompleted() ? 'app_dashboard' : 'app_onboarding_step2');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // DASHBOARD STRUCTURE — /structure/dashboard
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Tableau de bord de la structure partenaire.
     *
     * Accessible uniquement aux structures validées (ROLE_STRUCTURE + isStructurePartner).
     * Le StructureVoter effectue une double vérification : rôle ET flag BDD.
     * Cela protège contre les incohérences (ex: rôle attribué manuellement
     * sans que isStructurePartner soit à true).
     *
     * Variables Twig fournies :
     *   - orgProfile : le profil Organisation de la structure
     *   - resources  : les ressources soumises par cet utilisateur
     */
    #[Route('/dashboard', name: 'dashboard')]
    public function dashboard(): Response
    {
        // Le voter STRUCTURE_VIEW_DASHBOARD vérifie :
        //   1. que l'utilisateur a ROLE_STRUCTURE (via la hiérarchie Symfony)
        //   2. que son OrganizationProfile.isStructurePartner = true
        // Si l'une des deux conditions échoue → 403 Forbidden.
        $this->denyAccessUnlessGranted(StructureVoter::STRUCTURE_VIEW_DASHBOARD);

        /** @var User $user */
        $user = $this->getUser();

        // Récupère le profil — en théorie non-null car le voter l'a déjà vérifié,
        // mais on se protège en cas d'incohérence de données (ex : rôle attribué
        // manuellement sans que le profil OrganizationProfile ait été créé).
        $orgProfile = $this->orgRepository->findByUser($user);

        // Garde de sécurité : si le profil est introuvable malgré le voter,
        // on évite un crash Twig et on informe l'utilisateur.
        if ($orgProfile === null) {
            $this->addFlash('error', 'Profil structure introuvable. Contactez l\'administrateur.');
            return $this->redirectToRoute('app_dashboard');
        }

        // Récupère toutes les ressources soumises par cet utilisateur.
        //
        // On utilise findByUser() du ResourceRepository plutôt que findBy() natif
        // de Doctrine, car findByUser() fait un leftJoin sur resourceType avec
        // addSelect('rt') : cela charge la relation en une seule requête SQL
        // (eager loading) et évite le problème N+1 dans le template Twig.
        //
        // Sans ce join, chaque appel à resource.resourceType.name dans le template
        // déclencherait une requête SQL séparée — coûteux si la structure a
        // soumis de nombreuses ressources.
        $resources = $this->resourceRepository->findByUser($user);

        return $this->render('structure/dashboard.html.twig', [
            'orgProfile' => $orgProfile,
            'resources'  => $resources,
        ]);
    }
}
