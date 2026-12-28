<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\Matching\MatchResult;
use App\Entity\User;
use App\Enum\ArtistLookingFor;
use App\Enum\Country;
use App\Enum\LegalStatus;
use App\Repository\CourseRepository;
use App\Repository\DisciplineRepository;
use App\Repository\ForumThreadRepository;
use App\Repository\ResourceAlertRepository;
use App\Repository\ResourceRepository;
use App\Security\Voter\MatchingVoter;
use App\Security\Voter\StructureVoter;
use App\Service\EventAgendaService;
use App\Service\MatchingFormSessionService;
use App\Service\MatchingProfileChecker;
use App\Service\MatchingService;
use App\Service\SubscriptionChecker;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Contrôleur de la page d'accueil publique.
 *
 * La vitrine (/) est accessible à TOUS, connectés ou non.
 * La navbar dans base.html.twig gère déjà l'affichage conditionnel
 * (bouton "Connexion" vs avatar utilisateur).
 *
 * AJOUT LOT C (ADR-0021) :
 *   Si l'utilisateur est connecté et a ROLE_ARTIST, on calcule ses matchs
 *   via MatchingService et on les passe au template pour la section swipe.
 *
 * ÉVOLUTION ADR-0033 (2026-07-06, révise ADR-0026) :
 *   La connexion est OBLIGATOIRE pour accéder au matching, et ce DÈS le mur
 *   d'accroche (fini le formulaire visible par les visiteurs de l'ADR-0026
 *   "mise à jour accroche par le formulaire" — cf. cet ADR pour l'historique).
 *   Le Twig gère maintenant ces états :
 *     1. Visiteur non connecté → mur de connexion (matching/_matching_login_wall.html.twig,
 *        géré côté Twig uniquement, ce controller ne prépare aucune donnée de formulaire
 *        pour ce cas)
 *     2. Utilisateur connecté avec profil complet (ROLE_ARTIST) → section swipe
 *     3. Utilisateur connecté avec profil incomplet (artiste ou non) → formulaire matching
 *
 * ÉVOLUTION ADR-0044 (D6, règle « Structure seulement ») :
 *   Une structure validée et une demande de compte structure (choix « Structure » à
 *   l'inscription, demande envoyée ou refusée) n'ont pas droit au matching
 *   (MatchingVoter::MATCHING_FORM) : le formulaire n'est plus préparé pour elles, et
 *   la variable structureHome dit au Twig quel bloc structure afficher à la place.
 *   Un artiste qui demande un compte structure garde le matching jusqu'à la validation.
 */
final class HomeController extends AbstractController
{
    /**
     * Nombre d'opportunités affichées dans la section "Ça se passe maintenant".
     * Correspond exactement au nombre de cartes statiques qu'il y avait avant
     * la dynamisation — on garde la même grille.
     */
    private const int OPPORTUNITIES_COUNT = 3;

    /**
     * Nombre de fils de discussion affichés dans la section "Communauté".
     * Correspond au nombre de .lp-thread codés en dur remplacés par la boucle Twig.
     */
    private const int THREADS_COUNT = 3;

    /**
     * Nombre maximum de matchs chargés pour la section swipe.
     * On ne charge pas tous les matchs (potentiellement des centaines) :
     * l'UI affiche les cartes une à une, 20 suffit pour un swipe fluide.
     * Si l'artiste a swipé tout, le JS affichera un état vide propre.
     */
    private const int SWIPE_MATCHES_LIMIT = 20;

    /**
     * Injection des repositories via le constructeur.
     *
     * Symfony résout automatiquement les dépendances grâce à l'autowiring :
     * le type-hint suffit, pas besoin de configuration dans services.yaml.
     *
     * On utilise readonly pour respecter les bonnes pratiques PHP 8.1+ :
     * une fois injectés, les repositories ne doivent pas être réaffectés.
     *
     * NOTE LOT C (correctif) : ResourceFavoriteRepository a été retiré.
     * La variable $favoriteIds était calculée et passée au template mais
     * n'était jamais lue dans le Twig — requête SQL inutile à chaque visite
     * de la home par un artiste. On ne marque pas les favoris dans le swipe
     * (décision Lot C : le bouton "Intéressé(e)" ajoute toujours en favori,
     * jamais de toggle depuis le swipe).
     */
    public function __construct(
        private readonly ResourceRepository        $resourceRepository,
        private readonly ForumThreadRepository     $forumThreadRepository,
        // MatchingService : calcul des matchs artiste <-> ressources (Lot B/C)
        private readonly MatchingService           $matchingService,
        // Pour savoir si l'utilisateur a déjà une alerte de matching active
        private readonly ResourceAlertRepository   $alertRepository,
        // SubscriptionChecker : gestion du paywall freemium (Lot D ADR-0022)
        private readonly SubscriptionChecker       $subscriptionChecker,
        // CsrfTokenManager : génération du token CSRF pour /swipe/record-view (Lot D)
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        // DisciplineRepository : pour passer les disciplines au formulaire matching home
        private readonly DisciplineRepository      $disciplineRepository,
        // MatchingFormSessionService : lecture des réponses sauvegardées en session
        private readonly MatchingFormSessionService $matchingFormSessionService,
        // MatchingProfileChecker : SOURCE DE VÉRITÉ UNIQUE pour la complétude du profil matching
        // Remplace le calcul inline qui était dupliqué ici et dans MatchingController
        private readonly MatchingProfileChecker    $profileChecker,
        private readonly CourseRepository          $courseRepository,
        private readonly EventAgendaService        $eventAgendaService,
    ) {}

    /**
     * Page d'accueil — route "/"
     *
     * La route est nommée "app_home" — on peut y faire référence
     * dans les templates avec : path('app_home')
     *
     * DONNÉES PASSÉES AU TEMPLATE :
     *   opportunities    Resource[]     — N dernières opportunités publiées
     *   recentThreads    ForumThread[]  — N derniers fils de discussion
     *   swipeMatches     array<array>   — Matchs sérialisés pour le swipe (ou [])
     *   swipeCount       int            — Nombre total de matchs positifs
     *   profileComplete  bool           — Le profil artiste est-il utilisable pour le matching ?
     *   hasAlert         bool           — L'artiste a-t-il déjà une alerte active ?
     *   swipeCsrfToken       string|null    — Token CSRF pour le toggle favori et l'alerte
     *   alertCsrfToken       string|null    — Token CSRF spécifique à la création d'alerte
     *   isArtist             bool           — L'utilisateur connecté est-il un artiste ?
     *   isSubscribed         bool           — L'utilisateur est-il abonné (ou admin) ? (Lot D)
     *   swipeRemainingViews  int            — Consultations de matchs restantes aujourd'hui (Lot D)
     *   swipeLimitReached    bool           — Limite quotidienne atteinte ? (Lot D)
     *   swipeRecordViewCsrf  string|null    — Token CSRF pour POST /swipe/record-view (Lot D)
     *   structureHome        string|null    — Bloc structure à la place du matching (ADR-0044) :
     *                                         'validated' (structure validée), 'to_send',
     *                                         'pending' ou 'rejected' (demande de compte
     *                                         structure), null pour tous les autres comptes
     */
    #[Route('/', name: 'app_home')]
    public function index(Request $request): Response
    {
        // On affiche la vitrine pour tout le monde.
        // La navbar se charge d'adapter son contenu selon l'état de connexion
        // via {{ app.user }} dans base.html.twig.

        // ── Chargement des opportunités pour la section "Ça se passe maintenant" ──
        $opportunities = $this->resourceRepository->findPublished(
            typeId:       null,
            disciplineId: null,
            search:       null,
            page:         1,
            limit:        self::OPPORTUNITIES_COUNT,
            // hideExpired: true → la vitrine est une surface publique.
            hideExpired:  true,
        );

        // ── Chiffres RÉELS du bento d'accueil (maquette, annexe A) ────────────────
        // La maquette affiche « 240+ opportunités », « 2 formations dispo » et les
        // prochaines dates d'événements : ce sont des chiffres d'exemple. Ici on
        // n'affiche que ce qui existe vraiment en base — jamais un chiffre inventé.
        //
        // Opportunités ouvertes : même filtre que la liste (échéances passées exclues).
        $openOpportunitiesCount = $this->resourceRepository->countPublished(hideExpired: true);

        // Formations disponibles : findAllPublished() exclut déjà les événements
        // (ils ont leur propre tuile et leur propre page /evenements).
        $availableCoursesCount = count($this->courseRepository->findAllPublished());

        // Les deux prochains rendez-vous (événements et lives), du plus proche au plus lointain.
        $upcomingEvents = array_slice($this->eventAgendaService->getUpcoming(), 0, 2);

        // ── Chargement des fils de discussion pour le widget "Communauté" ─────────
        $recentThreads = $this->forumThreadRepository->findRecentForHome(self::THREADS_COUNT);

        // ── Données de matching (seulement pour les artistes connectés) ───────────
        //
        // On initialise les valeurs par défaut : ces variables seront renvoyées
        // telles quelles si l'utilisateur n'est pas connecté ou n'est pas artiste.
        $swipeMatches    = [];     // Cartes à afficher dans la section swipe
        $swipeCount      = 0;      // Compteur de matchs positifs
        $profileComplete = false;  // Le profil permet-il un matching pertinent ?
        $hasAlert        = false;  // L'artiste a-t-il déjà une alerte active ?
        $isArtist        = false;  // L'utilisateur est-il artiste ?
        // Tokens CSRF pour les actions POST depuis le swipe
        // Ils ne sont générés que si l'utilisateur est connecté.
        $swipeCsrfToken  = null;
        $alertCsrfToken  = null;

        // ── Variables du paywall freemium (Lot D ADR-0022) ──────────────────────
        // Initialisées avec les valeurs "accès libre" par défaut.
        // Seront recalculées si l'utilisateur est artiste connecté.
        $isSubscribed        = false; // L'utilisateur est-il abonné (ou admin) ?
        $swipeRemainingViews = 0;     // Consultations de matchs restantes aujourd'hui
        $swipeLimitReached   = false; // Limite quotidienne atteinte ?
        $swipeRecordViewCsrf = null;  // Token CSRF pour POST /swipe/record-view

        // getUser() retourne null si non connecté, sinon l'objet utilisateur.
        $user = $this->getUser();

        // ── Bloc structure (ADR-0044, D6) ─────────────────────────────────────────
        // Les structures et les demandes de structure voient un bloc structure à la
        // place du formulaire de matching. Les décisions passent par StructureVoter :
        //   - STRUCTURE_ONLY    : structure validée, sans droit artiste → 'validated' ;
        //   - STRUCTURE_PENDING : demande de compte structure pas encore validée →
        //     'to_send' (formulaire pas encore envoyé), 'pending' ou 'rejected'.
        // null pour un visiteur, un artiste (même s'il a une demande en cours : il garde
        // le matching jusqu'à la validation) et un admin.
        $structureHome = null;
        if ($user instanceof User) {
            if ($this->isGranted(StructureVoter::STRUCTURE_ONLY)) {
                $structureHome = 'validated';
            } elseif ($this->isGranted(StructureVoter::STRUCTURE_PENDING)) {
                $structureHome = $user->getStructureRequestStatus(); // 'to_send', 'pending' ou 'rejected'
            }
        }

        if ($user instanceof User && $this->isGranted('ROLE_ARTIST')) {
            // L'utilisateur est connecté ET artiste : on charge les données de swipe.
            $isArtist = true;

            // ── Vérification de l'abonnement (paywall Lot D) ─────────────────────
            // On calcule ici pour que le template puisse afficher le bon état.
            // isSubscribed() = true si ROLE_ADMIN OU abonnement Stripe actif.
            $isSubscribed = $this->subscriptionChecker->isSubscribed($user);

            // Nombre de consultations restantes aujourd'hui (fenêtre quotidienne UTC).
            // Pour les abonnés/admins : PHP_INT_MAX (qu'on convertit en -1 pour le JS).
            // Pour les gratuits : entre 0 et FREE_DAILY_MATCH_LIMIT.
            // La fenêtre se réinitialise à minuit UTC chaque jour.
            $rawRemaining        = $this->subscriptionChecker->getRemainingMatchViews($user);
            // On borne à un entier raisonnable pour le Twig (PHP_INT_MAX serait absurde à afficher)
            $swipeRemainingViews = $isSubscribed ? PHP_INT_MAX : $rawRemaining;
            // La limite est atteinte si l'utilisateur n'est PAS abonné et n'a plus de consultation aujourd'hui
            $swipeLimitReached   = !$isSubscribed && $rawRemaining <= 0;

            // ── Token CSRF pour l'endpoint record-view (Lot D) ───────────────────
            // Généré ici pour que swipe.js puisse l'utiliser sans lire le DOM.
            // On passe le token au template en data-attribute sur la section swipe.
            // CsrfTokenManagerInterface est injecté dans le constructeur (autowiring).
            $swipeRecordViewCsrf = $this->csrfTokenManager
                ->getToken('swipe_record_view')
                ->getValue();

            // ── Calcul de la complétude du profil ────────────────────────────────
            // On délègue ENTIÈREMENT à MatchingProfileChecker : c'est la SOURCE
            // DE VÉRITÉ UNIQUE (principe DRY). Les critères Option B vérifiés :
            //   1. ArtistProfile non null
            //   2. displayName non vide (après trim)
            //   3. location non vide (NOUVEAU critère Option B)
            //   4. Au moins 1 discipline renseignée
            //   5. lookingFor non vide (sur User)
            // Voir App\Service\MatchingProfileChecker pour le détail complet.
            $profileComplete = $this->profileChecker->isComplete($user);

            // ── Calcul des matchs (uniquement si profil utilisable ET pas limite atteinte) ──
            // Si la limite est atteinte, on ne calcule pas les matchs : pas de cartes à afficher.
            // Le template affichera l'état "limite atteinte" à la place.
            if ($profileComplete && !$swipeLimitReached) {
                // getMatchesForUser() retourne TOUS les matchs triés par score desc.
                // On ne charge que les N premiers pour éviter de sérialiser des centaines
                // de MatchResult en mémoire — la section swipe en a besoin de peu.
                $allMatches = $this->matchingService->getMatchesForUser($user);

                // Filtre : on ne garde que les matchs positifs (score > 0)
                $positiveMatches = array_filter(
                    $allMatches,
                    fn(MatchResult $r) => $r->score > 0
                );

                // On compte le total AVANT de tronquer (pour le compteur affiché)
                $swipeCount = count($positiveMatches);

                // On tronque aux N premiers pour la section swipe
                $positiveMatches = array_slice(array_values($positiveMatches), 0, self::SWIPE_MATCHES_LIMIT);

                // On sérialise chaque MatchResult en tableau PHP simple
                // (MatchResult::toArray() expose tous les champs nécessaires au template)
                $swipeMatches = array_map(
                    fn(MatchResult $r) => $r->toArray(),
                    $positiveMatches
                );

                // ── État de l'alerte ──────────────────────────────────────────────
                // On vérifie si une alerte active existe pour cet utilisateur.
                // Cela permet au template de changer le libellé du bouton
                // ("Alerte activée" au lieu de "Créer une alerte") sans refresh.
                $existingAlert = $this->alertRepository->findByUser($user);
                $hasAlert = $existingAlert !== null && $existingAlert->isNotifyOnNewResource();
            }

            // ── Génération des tokens CSRF pour le JavaScript ─────────────────────
            // Les tokens sont générés UNIQUEMENT si l'utilisateur est artiste,
            // car les boutons POST sont absents du HTML pour les non-artistes.
            //
            // swipeCsrfToken : utilisé par le JS pour le POST toggle favori.
            //   Le nom 'resource_favorite_{id}' est construit dans le JS en
            //   concaténant ce préfixe avec l'ID de la ressource. Ici on passe
            //   un token "générique" : le vrai token par ressource est généré
            //   via Twig csrf_token() dans la boucle du template pour chaque carte.
            //   On passe donc null ici — le template génère les tokens par carte.
            //
            // alertCsrfToken : token unique pour POST /swipe/alert
            //   Généré une seule fois pour tout le formulaire d'alerte
            //   (il n'est pas lié à une ressource spécifique).
            //
            // Note : csrf_token() est disponible dans Twig via le service CSRF.
            // On ne le génère PAS en PHP dans le controller : Twig le fait directement.
            // La génération PHP ci-dessous serait redondante (le template utilise
            // {{ csrf_token('swipe_alert') }} directement).
            //
            // swipeRecordViewCsrf : déjà généré ci-dessus dans le bloc paywall Lot D.
        }

        // ── Données pour le formulaire matching home ──────────────────────────────
        //
        // RÈGLE (ADR-0033, révise ADR-0026) :
        //   Le formulaire de matching n'est plus JAMAIS préparé pour un visiteur non
        //   connecté. Un visiteur voit désormais un MUR DE CONNEXION
        //   (matching/_matching_login_wall.html.twig, rendu directement par le Twig
        //   sans données du controller) : "se connecter d'abord, remplir ensuite".
        //   Le formulaire multi-étapes reste réservé aux utilisateurs CONNECTÉS au
        //   profil incomplet (artiste ou non).
        //
        // Cas où le formulaire est préparé : utilisateur CONNECTÉ ET profil PAS complet.
        //   $profileComplete vaut false par défaut (initialisé en haut de la méthode)
        //   et n'est mis à true que pour un artiste connecté au profil complet.
        //
        // Cas où le formulaire N'est PAS préparé (aucun chargement SQL inutile) :
        //   - Visiteur non connecté (quel que soit son profil, puisqu'il n'en a pas)
        //     → le Twig affiche le mur de connexion.
        //   - Artiste connecté avec profil complet → le Twig affiche la section swipe.
        //   - ADR-0044 : compte sans droit au matching (structure validée, demande de
        //     compte structure) → le Twig affiche le bloc structure (structureHome).
        //     Ni disciplines, ni données de session, ni jeton CSRF 'matching_form' :
        //     MatchingFormController refuse d'ailleurs ces comptes avant le CSRF.
        $needsMatchingForm = ($user instanceof User)
            && !$profileComplete
            && $this->isGranted(MatchingVoter::MATCHING_FORM);
        $matchingFormDisciplines = $needsMatchingForm
            ? $this->disciplineRepository->findAll()
            : [];
        $matchingFormSessionData = $needsMatchingForm
            ? $this->matchingFormSessionService->getSessionData($request->getSession())
            : [];

        // ── Pré-remplissage du formulaire pour les artistes avec profil incomplet ──
        //
        // ÉVOLUTION OPTION B :
        //   Les champs display_name et location sont désormais collectés dans le
        //   formulaire matching. On pré-remplit ces champs avec les valeurs existantes
        //   du profil artiste (si elles existent) pour faciliter la saisie.
        //
        //   Logique de priorité :
        //     1. Si la session contient déjà une valeur (l'artiste a commencé à remplir
        //        mais n'a pas encore soumis) → on utilise la valeur de session.
        //     2. Sinon, si le profil artiste existe en BDD → on récupère la valeur existante.
        //     3. Sinon → chaîne vide (le champ s'affiche vide).
        //
        //   Ces variables sont disponibles dans le template même si le formulaire
        //   n'est pas affiché (valeur '' dans ce cas) — Twig ne plantera pas.
        $matchingForm_displayName = '';
        $matchingForm_location    = '';

        if ($needsMatchingForm) {
            // NOTE (ADR-0033) : $needsMatchingForm implique désormais TOUJOURS
            // $user instanceof User (voir sa définition ci-dessus) — un visiteur non
            // connecté ne rentre plus jamais dans ce bloc. PHPStan narrowe donc $user
            // en User dans toute la portée de ce bloc (d'où l'absence de nouvelle
            // vérification "$user instanceof User" ci-dessous : elle serait signalée
            // "always true" au niveau 6).

            // Priorité 1 : données en session (saisie en cours)
            $sessionDisplayName = $matchingFormSessionData['display_name'] ?? null;
            $sessionLocation    = $matchingFormSessionData['location'] ?? null;

            if ($sessionDisplayName !== null && $sessionDisplayName !== '') {
                $matchingForm_displayName = $sessionDisplayName;
            } elseif ($user->getArtistProfile() !== null) {
                // Priorité 2 : valeur existante en BDD (profil artiste partiel).
                // getDisplayName() retourne string (non nullable) → on compare à '' directement.
                $existingDisplayName = $user->getArtistProfile()->getDisplayName();
                $matchingForm_displayName = $existingDisplayName !== '' ? $existingDisplayName : '';
            }

            if ($sessionLocation !== null && $sessionLocation !== '') {
                $matchingForm_location = $sessionLocation;
            } elseif ($user->getArtistProfile() !== null) {
                // Priorité 2 : valeur existante en BDD (profil artiste partiel).
                // getLocation() retourne ?string → null si non renseigné.
                $existingLocation = $user->getArtistProfile()->getLocation();
                $matchingForm_location = $existingLocation !== null ? $existingLocation : '';
            }
        }

        // Token CSRF pour le formulaire matching multi-étapes.
        // Le nom 'matching_form' est partagé avec MatchingFormController::saveStep()
        // et MatchingFormController::submit().
        // On ne le génère QUE si le formulaire est réellement affiché ($needsMatchingForm) :
        // inutile pour les visiteurs non connectés (qui voient un CTA de connexion).
        $matchingFormCsrf = $needsMatchingForm
            ? $this->csrfTokenManager->getToken('matching_form')->getValue()
            : null;

        return $this->render('vitrine/index.html.twig', [
            // ── Section opportunités publiques ──────────────────────────────────
            'opportunities'   => $opportunities,
            // ── Section communauté / forum ──────────────────────────────────────
            'recentThreads'   => $recentThreads,
            // ── Chiffres réels du bento d'accueil ───────────────────────────────
            'openOpportunitiesCount' => $openOpportunitiesCount, // int
            'availableCoursesCount'  => $availableCoursesCount,  // int
            'upcomingEvents'         => $upcomingEvents,         // list<AgendaItem>, 2 au plus

            // ── Formulaire multi-étapes matching (utilisateur connecté, profil incomplet) ──
            // Ces variables alimentent le partial matching/_matching_form.html.twig.
            // NOTE (ADR-0033) : 'matchingForm_isLoggedIn' a été retiré — ce partial n'est
            // plus JAMAIS inclus pour un visiteur non connecté (le Twig affiche le mur
            // de connexion à la place), la variable était donc devenue toujours vraie.
            'matchingForm_disciplines'   => $matchingFormDisciplines,
            'matchingForm_lookingFor'    => ArtistLookingFor::cases(),
            'matchingForm_legalStatuses' => LegalStatus::cases(),
            'matchingForm_savedData'     => $matchingFormSessionData,
            'matchingForm_csrfToken'     => $matchingFormCsrf,
            // Pré-remplissage Option B : nom et localisation pour les artistes
            // avec un profil existant (partiel ou complet) qui revoient le formulaire.
            // '' si inconnu → le champ s'affiche vide, l'artiste saisit.
            'matchingForm_displayName'   => $matchingForm_displayName,
            'matchingForm_location'      => $matchingForm_location,
            // Liste des pays regroupés par optgroup pour le <select> de localisation.
            // casesGroupedFr() retourne array<string, list<Country>> :
            //   'France et Outre-mer' → [France, Guadeloupe, Guyane, ...]
            //   'Europe'              → [Albanie, Allemagne, ...]
            // Le template _matching_form.html.twig itère sur ces groupes pour
            // rendre des <optgroup> dans le <select name="location">.
            'matchingForm_countries'     => Country::casesGroupedFr(),

            // ── Section swipe matching (Lot C) ───────────────────────────────────
            // Chaque match est un tableau avec les clés : resource_id, title,
            // resource_type, score, breakdown, deadline, city, country, logo_url, external_url.
            // (Voir MatchResult::toArray() pour la structure complète.)
            'swipeMatches'    => $swipeMatches,
            // Nombre total de matchs positifs (peut dépasser SWIPE_MATCHES_LIMIT
            // si l'artiste a beaucoup de matchs — on l'affiche dans le compteur).
            'swipeCount'      => $swipeCount,
            // false → profil incomplet → le template affiche l'invitation à compléter
            // true  → profil utilisable → le template affiche les cartes de swipe
            'profileComplete' => $profileComplete,
            // false → pas d'alerte active → le bouton "Créer une alerte" est disponible
            // true  → alerte déjà active → on affiche "Alerte activée" à la place
            'hasAlert'        => $hasAlert,
            // true = l'utilisateur a ROLE_ARTIST (pour les blocs conditionnels Twig)
            'isArtist'        => $isArtist,

            // ── Variables paywall freemium (Lot D ADR-0022) ──────────────────────
            // isSubscribed : true si ROLE_ADMIN OU abonnement Stripe actif
            'isSubscribed'         => $isSubscribed,
            // swipeRemainingViews : nombre de consultations restantes aujourd'hui (PHP_INT_MAX si abonné/admin)
            'swipeRemainingViews'  => $swipeRemainingViews,
            // swipeLimitReached : true si utilisateur gratuit ayant atteint sa limite quotidienne
            'swipeLimitReached'    => $swipeLimitReached,
            // swipeRecordViewCsrf : token CSRF pour POST /swipe/record-view (null si non artiste)
            'swipeRecordViewCsrf'  => $swipeRecordViewCsrf,
            // swipeDailyLimit : la constante limite quotidienne pour affichage dans l'UI
            // (renommée depuis swipeWeeklyLimit — passage hebdo → quotidien, juin 2026)
            'swipeDailyLimit'      => SubscriptionChecker::FREE_DAILY_MATCH_LIMIT,

            // ── Bloc structure (ADR-0044, D6) ────────────────────────────────────
            // 'validated', 'to_send', 'pending', 'rejected' ou null (voir plus haut).
            'structureHome'        => $structureHome,
        ]);
    }
}
