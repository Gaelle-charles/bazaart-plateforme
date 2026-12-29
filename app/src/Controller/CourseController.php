<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Course;
use App\Entity\Lesson;
use App\Enum\CourseLevel;
use App\Repository\CourseRepository;
use App\Repository\LessonProgressRepository;
use App\Service\CourseService;
use App\Service\EventRegistrationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * CourseController — Parcours public des formations.
 *
 * Ce controller gère toutes les routes accessibles aux utilisateurs :
 *   - /formations          → catalogue (toutes les formations publiées)
 *   - /formations/{slug}   → page de vente d'une formation
 *   - /formations/{slug}/enroll          → inscription (POST)
 *   - /formations/{slug}/learn           → espace apprenant (vue d'ensemble)
 *   - /formations/{slug}/learn/{id}      → lecteur de leçon
 *   - /formations/{slug}/learn/{id}/progress → mise à jour progression (AJAX)
 *
 * Convention Symfony : le préfixe de route est déclaré sur la classe avec
 * #[Route('/formations', name: 'app_course_')]. Chaque méthode complète
 * le nom de route avec son suffixe (ex: 'index' → 'app_course_index').
 *
 * Principe thin controller : la logique métier est dans CourseService.
 * Ce controller ne fait que :
 *   1. Récupérer les données via les repositories
 *   2. Déléguer les opérations à CourseService
 *   3. Retourner la bonne réponse HTTP (render, redirect, JsonResponse)
 */
#[Route('/formations', name: 'app_course_')]
class CourseController extends AbstractController
{
    /**
     * Injection par constructeur (pattern préféré en Symfony 7.x).
     * readonly = la propriété ne peut pas être réassignée après l'injection.
     */
    public function __construct(
        private readonly CourseService            $courseService,
        private readonly EventRegistrationService $eventRegistrationService,
        private readonly CourseRepository         $courseRepository,
        private readonly LessonProgressRepository $progressRepository,
        private readonly EntityManagerInterface   $em,
    ) {}

    // ─── Catalogue public ─────────────────────────────────────────────────────

    /**
     * GET /formations — Catalogue des formations publiées, filtrable par l'URL.
     *
     * Accessible sans authentification (formations visibles par tous).
     * Seules les formations isPublished = true sont affichées.
     *
     * Filtres (les pilules à droite de « CATAlogue », sans JavaScript) :
     *   /formations                       → tout
     *   /formations?niveau=debutant       → un niveau (cf. CourseLevel::slug())
     *   /formations?gratuit=1             → uniquement les gratuites
     * Les deux peuvent se cumuler (?niveau=debutant&gratuit=1).
     *
     * Répartition des rôles (contrôleur fin) :
     *   - validation de `niveau` : CourseLevel::tryFromSlug() (inconnu → null = tout) ;
     *   - requêtes : CourseRepository ;
     *   - ici : lire l'URL, passer les variables au gabarit.
     */
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        // getString() garantit une chaîne (vide si le paramètre est absent).
        // tryFromSlug() renvoie null si elle ne correspond à aucun niveau.
        $level = CourseLevel::tryFromSlug($request->query->getString('niveau'));

        // getBoolean() : "1", "true", "on", "yes" → true ; tout le reste → false
        $freeOnly = $request->query->getBoolean('gratuit');

        // Course[] triés par publishedAt DESC, filtrés côté base
        $courses = $this->courseRepository->findPublishedFiltered($level, $freeOnly);

        return $this->render('course/index.html.twig', [
            'courses'         => $courses,
            // Compteur « N formations disponibles » : suit le filtre actif
            'totalCourses'    => count($courses),
            // État des pilules
            'activeLevel'     => $level,
            'freeOnly'        => $freeOnly,
            // Pilules à proposer : seulement celles qui mènent à des formations
            'availableLevels' => $this->courseRepository->findPublishedLevels(),
            'hasFreeCourses'  => $this->courseRepository->hasPublishedFreeCourse(),
        ]);
    }

    // ─── Page de vente ────────────────────────────────────────────────────────

    /**
     * GET /formations/{slug} — Page de présentation d'une formation.
     *
     * Accessible sans authentification.
     * Les admins peuvent voir les formations non publiées (pour prévisualisation).
     * Les visiteurs et les membres ne voient que les formations publiées, et un
     * membre déjà inscrit garde la page d'une formation retirée du site.
     */
    #[Route('/{slug}', name: 'show', methods: ['GET'])]
    public function show(string $slug, bool $eventPage = false): Response
    {
        // $eventPage n'est PAS lu dans l'URL : il vaut true uniquement quand
        // EventController::show() nous transmet la requête (/evenements/{slug}).
        // Il sert à donner à chaque contenu SA bonne adresse (voir plus bas).
        // ── Récupération de la formation ─────────────────────────────────────
        // Si l'utilisateur est admin → chercher par slug (publiée ou non)
        // Sinon → une publiée, ou une retirée du site si la personne y est inscrite
        if ($this->isGranted('ROLE_ADMIN')) {
            // findOneBy est la méthode magique de ServiceEntityRepository
            $course = $this->courseRepository->findOneBy(['slug' => $slug]);
        } else {
            /** @var \App\Entity\User|null $visitor null = visiteur non connecté */
            $visitor = $this->getUser();
            // null si brouillon, ou si retirée du site et personne non inscrite
            $course  = $this->courseService->findVisibleBySlug($slug, $visitor);
        }

        // 404 si la formation n'existe pas (ou n'est pas publiée pour les non-admins)
        if ($course === null) {
            throw $this->createNotFoundException(
                sprintf('La formation "%s" est introuvable ou non publiée.', $slug)
            );
        }

        // ── Vérifier si l'utilisateur est inscrit ────────────────────────────
        // ── Une adresse par nature de contenu ────────────────────────────────
        // Un événement est stocké comme une formation de type EVENEMENT, mais pour
        // le public ce n'est PAS une formation : sa fiche vit sous /evenements/…
        // Si on arrive par la « mauvaise » adresse, on redirige (301 = définitif,
        // les moteurs de recherche et les anciens liens suivent tout seuls).
        if ($course->isEvent() && !$eventPage) {
            return $this->redirectToRoute('app_event_show', ['slug' => $slug], Response::HTTP_MOVED_PERMANENTLY);
        }
        if (!$course->isEvent() && $eventPage) {
            return $this->redirectToRoute('app_course_show', ['slug' => $slug], Response::HTTP_MOVED_PERMANENTLY);
        }

        $enrollment = null;
        $isEnrolled = false;

        if ($this->getUser() !== null) {
            // getUser() retourne ?UserInterface, on caste en User pour le service
            /** @var \App\Entity\User $user */
            $user       = $this->getUser();
            $enrollment = $this->courseService->findEnrollment($course, $user);
            $isEnrolled = ($enrollment !== null);
        }

        // ── Données supplémentaires pour les événements ──────────────────────
        // Pour une formation EVENEMENT, on calcule le nombre de places restantes
        // via un COUNT SQL (et non via la collection en mémoire — cf. Phase 1 N+1).
        // seatsRemaining = null si capacité illimitée, 0 si complet, int si places dispo.
        $seatsRemaining = null;
        if ($course->isEvent()) {
            $seatsRemaining = $this->eventRegistrationService->getSeatsRemaining($course);
        }

        return $this->render('course/show.html.twig', [
            'course'          => $course,
            'isEnrolled'      => $isEnrolled,
            'enrollment'      => $enrollment,
            // Uniquement peuplé pour les formations EVENEMENT :
            'seatsRemaining'  => $seatsRemaining,
        ]);
    }

    // ─── Inscription ─────────────────────────────────────────────────────────

    /**
     * POST /formations/{slug}/enroll — Inscription à une formation ou un événement.
     *
     * Requiert d'être authentifié (IS_AUTHENTICATED_FULLY).
     * Vérifie le token CSRF pour protéger contre les requêtes forgées.
     *
     * Flux selon le type de formation :
     *
     *   CONTENU gratuit :
     *     → CourseService::enrollUser() + redirect /learn
     *
     *   EVENEMENT gratuit (priceInCents = null ou 0) :
     *     → EventRegistrationService::registerForEvent() + flash success + redirect dashboard
     *       (contrôle capacité + anti-doublon + email de confirmation)
     *
     *   EVENEMENT payant (priceInCents > 0) :
     *     → Redirect vers POST /formations/{slug}/payer (CoursePaymentController::pay)
     *       On n'initie pas le checkout ici pour respecter la séparation des responsabilités.
     *       Le contrôle de capacité est effectué AVANT d'initier le checkout dans pay().
     *
     * En cas d'erreur (doublon, token invalide, complet) : flash "error" + redirect show.
     */
    #[Route('/{slug}/enroll', name: 'enroll', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function enroll(string $slug, Request $request): Response
    {
        // ── Récupération de la formation ─────────────────────────────────────
        $course = $this->courseRepository->findPublishedBySlug($slug);
        if ($course === null) {
            throw $this->createNotFoundException('Formation introuvable.');
        }

        // ── Validation du token CSRF ──────────────────────────────────────────
        // Le token est généré dans show.html.twig : csrf_token('enroll_' ~ course.id)
        // Cette protection évite qu'un site tiers puisse inscrire l'utilisateur
        // à son insu via une requête forgée (CSRF attack).
        $tokenId = 'enroll_' . $course->getId();
        if (!$this->isCsrfTokenValid($tokenId, $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide. Veuillez réessayer.');
            return $this->redirectToRoute('app_course_show', ['slug' => $slug]);
        }

        /** @var \App\Entity\User $user */
        $user = $this->getUser();

        // ── Dispatch selon le type de formation ───────────────────────────────
        if ($course->isEvent()) {
            // ── Cas 1 : Événement PAYANT ──────────────────────────────────────
            // Si l'événement a un prix > 0, on redirige vers le flux Stripe.
            // CoursePaymentController::pay() gère le contrôle de capacité AVANT
            // de lancer la session Checkout.
            if ($course->getPriceInCents() !== null && $course->getPriceInCents() > 0) {
                // On redirige en POST vers la route de paiement.
                // Comme on ne peut pas faire un redirect POST direct en HTTP,
                // on passe par un redirect GET vers la page de détail avec un paramètre
                // qui déclenche le formulaire de paiement côté client.
                // Solution propre : soumettre directement le formulaire de paiement dans
                // show.html.twig (les deux formulaires — inscription gratuite ET paiement —
                // sont distincts dans le template). Ce cas ne devrait pas arriver en pratique
                // car le template show.html.twig affiche le formulaire de PAIEMENT (pas enroll)
                // pour les événements payants. Si l'utilisateur arrive ici par erreur,
                // on redirige vers la page de détail.
                $this->addFlash('info', 'Cet événement est payant. Veuillez utiliser le bouton de paiement.');
                return $this->redirectToRoute('app_course_show', ['slug' => $slug]);
            }

            // ── Cas 2 : Événement GRATUIT ─────────────────────────────────────
            // Inscription directe après contrôle de capacité + anti-doublon.
            try {
                $this->eventRegistrationService->registerForEvent($course, $user);
                $this->addFlash(
                    'success',
                    sprintf(
                        'Inscription confirmée ! Retrouvez l\'accès à "%s" dans votre tableau de bord.',
                        $course->getTitle(),
                    )
                );
            } catch (\RuntimeException $e) {
                // EventRegistrationService::createEventFullException() lève RuntimeException
                // si l'événement est complet
                $this->addFlash('error', $e->getMessage());
                return $this->redirectToRoute('app_course_show', ['slug' => $slug]);
            } catch (\LogicException $e) {
                // \LogicException = double inscription (utilisateur déjà inscrit)
                $this->addFlash('error', $e->getMessage());
                return $this->redirectToRoute('app_course_show', ['slug' => $slug]);
            }

            // Après inscription à un événement, on redirige vers le dashboard
            // (et non vers /learn qui n'a pas de sens pour un événement).
            // C'est là que l'utilisateur retrouvera le lien/adresse (ADR-0014 §4).
            return $this->redirectToRoute('app_dashboard');
        }

        // ── Cas 3 : Formation CONTENU (comportement existant inchangé) ────────
        try {
            // Délégation au service — toute la logique est là
            $this->courseService->enrollUser($course, $user);
            $this->addFlash('success', 'Inscription confirmée ! Bonne formation.');
        } catch (\LogicException $e) {
            // CourseService lève LogicException si l'utilisateur est déjà inscrit
            $this->addFlash('error', $e->getMessage());
            return $this->redirectToRoute('app_course_show', ['slug' => $slug]);
        }

        // Redirection vers l'espace apprenant après inscription réussie
        return $this->redirectToRoute('app_course_learn', ['slug' => $slug]);
    }

    // ─── Espace apprenant ─────────────────────────────────────────────────────

    /**
     * GET /formations/{slug}/learn — Tableau de bord de l'apprenant.
     *
     * Affiche le plan de la formation avec l'état de progression par leçon.
     * Accessible uniquement aux inscrits et aux admins.
     *
     * Données passées à la vue :
     *   - course      : la formation
     *   - enrollment  : l'inscription (pour progressPercent, completedAt)
     *   - modules     : CourseModule[] avec leçons chargées (via collection Doctrine)
     *   - progresses  : LessonProgress[] indexés par lesson_id pour lookup O(1) en Twig
     */
    #[Route('/{slug}/learn', name: 'learn', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function learn(string $slug): Response
    {
        // ── Récupération formation ────────────────────────────────────────────
        $course = $this->courseRepository->findOneBy(['slug' => $slug]);
        if ($course === null) {
            throw $this->createNotFoundException('Formation introuvable.');
        }

        /** @var \App\Entity\User $user */
        $user = $this->getUser();

        // ── Vérification de l'accès ───────────────────────────────────────────
        // L'admin peut toujours accéder pour prévisualiser
        $enrollment = $this->courseService->findEnrollment($course, $user);

        if ($enrollment === null && !$this->isGranted('ROLE_ADMIN')) {
            // L'utilisateur n'est pas inscrit et n'est pas admin → 403
            throw $this->createAccessDeniedException(
                'Vous devez vous inscrire à cette formation pour accéder au contenu.'
            );
        }

        // ── Progressions indexées par lesson_id ───────────────────────────────
        // On charge toutes les progressions de l'enrollment en une seule requête
        // et on les indexe par lesson_id pour un accès O(1) dans le template Twig.
        // Sans cela, Twig ferait N requêtes (N+1 problem).
        $progressesByLessonId = [];
        if ($enrollment !== null) {
            $progressList = $this->progressRepository->findByEnrollmentWithLesson($enrollment);
            foreach ($progressList as $progress) {
                // lesson_id est la clé → accès direct dans Twig : progresses[lesson.id]
                $progressesByLessonId[$progress->getLesson()->getId()] = $progress;
            }
        }

        return $this->render('course/learn.html.twig', [
            'course'     => $course,
            'enrollment' => $enrollment,
            // getModules() retourne la collection triée par orderPosition (via @ORM\OrderBy)
            'modules'    => $course->getModules(),
            'progresses' => $progressesByLessonId,
        ]);
    }

    // ─── Lecteur de leçon ─────────────────────────────────────────────────────

    /**
     * GET /formations/{slug}/learn/{lessonId} — Lecteur de leçon.
     *
     * Affiche la vidéo d'une leçon avec la navigation prev/next.
     * Accès autorisé si :
     *   - L'utilisateur est inscrit à la formation, OU
     *   - La leçon est isFreePreview = true (teaser gratuit) et la formation est
     *     publiée : un teaser s'arrête quand la formation est retirée du site, OU
     *   - L'utilisateur est ROLE_ADMIN
     *
     * @param int $lessonId L'ID de la leçon (paramètre de route)
     */
    #[Route('/{slug}/learn/{lessonId<\d+>}', name: 'lesson', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function lesson(string $slug, int $lessonId): Response
    {
        // ── Récupération de la formation ─────────────────────────────────────
        $course = $this->courseRepository->findOneBy(['slug' => $slug]);
        if ($course === null) {
            throw $this->createNotFoundException('Formation introuvable.');
        }

        /** @var \App\Entity\User $user */
        $user = $this->getUser();

        // ── Récupération de l'enrollment ─────────────────────────────────────
        $enrollment = $this->courseService->findEnrollment($course, $user);

        // ── Récupération de la leçon + vérification appartenance ─────────────
        // On cherche la leçon dans les modules du cours (pas directement en BDD)
        // pour vérifier qu'elle appartient bien à CETTE formation.
        $lesson     = null;
        $allLessons = []; // liste ordonnée de toutes les leçons du cours (pour prev/next)

        foreach ($course->getModules() as $module) {
            foreach ($module->getLessons() as $l) {
                $allLessons[] = $l;
                if ($l->getId() === $lessonId) {
                    $lesson = $l;
                }
            }
        }

        // La leçon n'existe pas OU n'appartient pas à ce cours → 404
        if ($lesson === null) {
            throw $this->createNotFoundException('Leçon introuvable dans cette formation.');
        }

        // ── Vérification des droits d'accès ──────────────────────────────────
        // Accès refusé (403) si :
        //   - Pas admin
        //   - Pas inscrit
        //   - La leçon n'est pas en preview gratuit d'une formation publiée
        $isAdmin        = $this->isGranted('ROLE_ADMIN');
        $isEnrolled     = ($enrollment !== null);
        $isFreePreview  = $lesson->isFreePreview() && $course->isPublished();

        if (!$isAdmin && !$isEnrolled && !$isFreePreview) {
            throw $this->createAccessDeniedException(
                'Accès réservé aux apprenants inscrits à cette formation.'
            );
        }

        // ── Navigation prev / next ────────────────────────────────────────────
        // On trouve la position de la leçon courante dans la liste ordonnée
        $currentIndex = array_search($lesson, $allLessons, strict: true);
        $prevLesson   = ($currentIndex > 0) ? $allLessons[$currentIndex - 1] : null;
        $nextLesson   = ($currentIndex < count($allLessons) - 1) ? $allLessons[$currentIndex + 1] : null;

        // ── Progression de la leçon courante ─────────────────────────────────
        $lessonProgress = null;
        if ($enrollment !== null) {
            $lessonProgress = $this->progressRepository->findByEnrollmentAndLesson(
                $enrollment,
                $lesson,
            );
        }

        return $this->render('course/lesson.html.twig', [
            'course'         => $course,
            'lesson'         => $lesson,
            'enrollment'     => $enrollment,
            'lessonProgress' => $lessonProgress,
            'prevLesson'     => $prevLesson,
            'nextLesson'     => $nextLesson,
        ]);
    }

    // ─── Progression AJAX ─────────────────────────────────────────────────────

    /**
     * POST /formations/{slug}/learn/{lessonId}/progress — Mise à jour de progression.
     *
     * Route AJAX appelée périodiquement par le lecteur de leçon.
     * Corps JSON attendu : { "position": int, "completed": bool }
     *
     * Retourne JSON : { "success": true, "progressPercent": int }
     *
     * Cette route est uniquement accessible aux utilisateurs authentifiés et inscrits.
     * Les admins non inscrits ne peuvent pas envoyer de progression (pas d'enrollment).
     *
     * @param int $lessonId L'ID de la leçon (paramètre de route)
     */
    #[Route('/{slug}/learn/{lessonId<\d+>}/progress', name: 'lesson_progress', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function lessonProgress(string $slug, int $lessonId, Request $request): JsonResponse
    {
        // ── Récupération formation + inscription ──────────────────────────────
        $course = $this->courseRepository->findOneBy(['slug' => $slug]);
        if ($course === null) {
            return new JsonResponse(['success' => false, 'error' => 'Formation introuvable.'], Response::HTTP_NOT_FOUND);
        }

        /** @var \App\Entity\User $user */
        $user       = $this->getUser();
        $enrollment = $this->courseService->findEnrollment($course, $user);

        if ($enrollment === null) {
            return new JsonResponse(
                ['success' => false, 'error' => 'Vous n\'êtes pas inscrit à cette formation.'],
                Response::HTTP_FORBIDDEN,
            );
        }

        // ── Récupération de la leçon ─────────────────────────────────────────
        $lesson = null;
        foreach ($course->getModules() as $module) {
            foreach ($module->getLessons() as $l) {
                if ($l->getId() === $lessonId) {
                    $lesson = $l;
                    break 2; // sort des deux foreach dès que la leçon est trouvée
                }
            }
        }

        if ($lesson === null) {
            return new JsonResponse(['success' => false, 'error' => 'Leçon introuvable.'], Response::HTTP_NOT_FOUND);
        }

        // ── Lecture du corps JSON ─────────────────────────────────────────────
        // getContent() retourne le corps brut de la requête (string JSON)
        $data      = json_decode($request->getContent(), associative: true) ?? [];
        // Valeur défensive : si "position" est absent ou invalide → 0
        $position  = isset($data['position']) && is_int($data['position'])
            ? max(0, $data['position'])
            : 0;
        // "completed" doit être un booléen JSON true/false
        $completed = isset($data['completed']) && $data['completed'] === true;

        // ── Délégation au service ─────────────────────────────────────────────
        try {
            $this->courseService->updateLessonProgress(
                enrollment:         $enrollment,
                lesson:             $lesson,
                lastPositionSeconds: $position,
                markCompleted:      $completed,
            );
        } catch (\Exception $e) {
            // Erreur inattendue → réponse 500 avec message générique
            return new JsonResponse(
                ['success' => false, 'error' => 'Erreur lors de la mise à jour.'],
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }

        // Rechargement de l'enrollment pour avoir progressPercent à jour
        $this->em->refresh($enrollment);

        return new JsonResponse([
            'success'         => true,
            'progressPercent' => $enrollment->getProgressPercent(),
        ]);
    }
}
