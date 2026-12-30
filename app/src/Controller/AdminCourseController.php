<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Course;
use App\Entity\CourseModule;
use App\Entity\Lesson;
use App\Enum\CourseEventMode;
use App\Enum\CourseLevel;
use App\Enum\CourseType;
use App\Repository\CourseEnrollmentRepository;
use App\Repository\CourseModuleRepository;
use App\Repository\CourseRepository;
use App\Service\CourseEventValidationService;
use App\Service\CourseService;
use App\Service\StripeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * AdminCourseController — Interface d'administration des formations.
 *
 * Réservé aux utilisateurs ayant le rôle ROLE_ADMIN.
 * Préfixe de route : /admin/formations (name: 'app_admin_course_')
 *
 * Ce controller gère :
 *   - La liste de toutes les formations (publiées + brouillons)
 *   - La création d'une nouvelle formation
 *   - L'édition d'une formation existante (infos + modules + leçons)
 *   - L'ajout de modules et de leçons via des formulaires inline
 *   - La publication d'une formation, et son retrait du site
 *
 * IMPORTANT : #[IsGranted] est déclaré sur la CLASSE entière.
 * Cela signifie que toutes les routes de ce controller exigent ROLE_ADMIN.
 * Symfony vérifie le rôle avant même d'entrer dans la méthode.
 * C'est la convention préférable à des check manuels dans chaque action.
 */
#[Route('/admin/formations', name: 'app_admin_course_')]
#[IsGranted('ROLE_ADMIN')]
class AdminCourseController extends AbstractController
{
    public function __construct(
        private readonly CourseService               $courseService,
        private readonly CourseEventValidationService $eventValidationService,
        private readonly CourseRepository            $courseRepository,
        private readonly CourseModuleRepository      $moduleRepository,
        private readonly CourseEnrollmentRepository  $enrollmentRepository,
        private readonly EntityManagerInterface      $em,
        private readonly StripeService               $stripeService,
    ) {}

    // ─── Liste admin de toutes les formations ─────────────────────────────────

    /**
     * GET /admin/formations — Liste toutes les formations (publiées + brouillons).
     *
     * Triées par createdAt DESC pour voir les plus récentes en premier.
     * Les deux statuts (publié / brouillon) sont affichés avec un badge distinctif.
     */
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        // findAllWithModulesAndLessons() charge formations + modules + leçons
        // en une seule requête SQL (FETCH JOIN) au lieu du problème N+1 que
        // causait l'ancien findBy() (1 requête + N lazy-loads par module).
        // Sans ça, le template Twig qui itère course.modules puis module.lessons
        // déclenchait des dizaines de requêtes supplémentaires.
        $courses = $this->courseRepository->findAllWithModulesAndLessons();

        return $this->render('admin/course/index.html.twig', [
            'courses' => $courses,
            // On passe les types pour afficher les badges CONTENU / ÉVÉNEMENT dans la liste
            'courseTypes' => CourseType::cases(),
        ]);
    }

    // ─── Création d'une nouvelle formation ────────────────────────────────────

    /**
     * GET|POST /admin/formations/new — Formulaire de création d'une formation.
     *
     * GET  → affichage du formulaire vide
     * POST → validation + création + redirection vers l'édition
     *
     * On n'utilise pas FormType de Symfony ici (surcharge pour V1).
     * Les champs sont validés manuellement (titre obligatoire, level valide).
     * Pour V2, migrer vers un CourseFormType pour une meilleure maintenabilité.
     *
     * Token CSRF : 'new_course' — généré dans le template, vérifié ici.
     */
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        // ── Traitement du formulaire soumis ──────────────────────────────────
        if ($request->isMethod('POST')) {

            // ── Validation CSRF ───────────────────────────────────────────────
            if (!$this->isCsrfTokenValid('new_course', $request->request->get('_token'))) {
                $this->addFlash('error', 'Token de sécurité invalide.');
                return $this->redirectToRoute('app_admin_course_new');
            }

            // ── Validation du titre ───────────────────────────────────────────
            $title = trim($request->request->getString('title'));
            if ($title === '') {
                $this->addFlash('error', 'Le titre de la formation est obligatoire.');
                return $this->redirectToRoute('app_admin_course_new');
            }

            // ── Validation du niveau ──────────────────────────────────────────
            $levelValue = $request->request->getString('level', CourseLevel::BEGINNER->value);
            // tryFrom() retourne null si la valeur n'est pas dans l'enum
            $level = CourseLevel::tryFrom($levelValue) ?? CourseLevel::BEGINNER;

            // ── Validation du type de formation ───────────────────────────────
            // tryFrom() retourne null si la valeur POST ne correspond pas à l'enum.
            // On retombe sur CONTENU par défaut (comportement historique préservé).
            $typeValue = $request->request->getString('type', CourseType::CONTENU->value);
            $type      = CourseType::tryFrom($typeValue) ?? CourseType::CONTENU;

            // ── Création de l'entité Formation ────────────────────────────────
            $course = new Course();
            $course->setTitle($title);
            $course->setLevel($level);
            $course->setType($type);

            // Champs optionnels — on nettoie avec trim() et on ignore les vides
            $subtitle = trim($request->request->getString('subtitle'));
            if ($subtitle !== '') {
                $course->setSubtitle($subtitle);
            }

            $instructorName = trim($request->request->getString('instructorName'));
            if ($instructorName !== '') {
                $course->setInstructorName($instructorName);
            }

            $trailerVideoUrl = trim($request->request->getString('trailerVideoUrl'));
            if ($trailerVideoUrl !== '') {
                // ── Validation du domaine vidéo (sécurité BLOCANTE) ───────────
                // On vérifie que l'URL provient d'un hébergeur autorisé avant
                // de la stocker. Sans cette vérification, n'importe quelle URL
                // serait injectée dans src="" d'une iframe (risque XSS/phishing).
                if (!$this->courseService->isAllowedVideoUrl($trailerVideoUrl)) {
                    $this->addFlash('danger', sprintf(
                        'URL vidéo non autorisée : seuls YouTube, Vimeo et Bunny Stream sont acceptés. URL reçue : "%s".',
                        $trailerVideoUrl
                    ));
                    return $this->redirectToRoute('app_admin_course_new');
                }
                $course->setTrailerVideoUrl($trailerVideoUrl);
            }

            $description = trim($request->request->getString('description'));
            if ($description !== '') {
                $course->setDescription($description);
            }

            // ── Champs événement (uniquement si type = EVENEMENT) ────────────
            // On les hydrate avant la validation pour que le service puisse
            // lire les valeurs et retourner des messages d'erreur précis.
            if ($type === CourseType::EVENEMENT) {
                $this->hydrateEventFields($course, $request);

                // Validation des champs événement via le service dédié
                $validationErrors = $this->eventValidationService->validate($course);
                if (!empty($validationErrors)) {
                    // On affiche toutes les erreurs en une seule passe pour éviter
                    // que l'admin doive revalider plusieurs fois
                    foreach ($validationErrors as $error) {
                        $this->addFlash('error', $error);
                    }
                    return $this->redirectToRoute('app_admin_course_new');
                }
            }

            // ── Génération du slug unique ─────────────────────────────────────
            // CourseService::generateSlug() gère la translittération et l'unicité
            $slug = $this->courseService->generateSlug($title);
            $course->setSlug($slug);

            // ── Persistance en base ───────────────────────────────────────────
            $this->em->persist($course);
            $this->em->flush();

            $successMessage = $type === CourseType::EVENEMENT
                ? sprintf('Événement "%s" créé. Vérifiez les informations et publiez quand vous êtes prêt.', $title)
                : sprintf('Formation "%s" créée. Ajoutez maintenant les modules et leçons.', $title);
            $this->addFlash('success', $successMessage);

            // Redirection vers l'édition pour ajouter les modules immédiatement
            return $this->redirectToRoute('app_admin_course_edit', ['id' => $course->getId()]);
        }

        // ── Affichage du formulaire vide (GET) ────────────────────────────────
        return $this->render('admin/course/new.html.twig', [
            // Niveaux disponibles pour le <select> de niveau
            'levels'     => CourseLevel::cases(),
            // Types disponibles pour le <select> de type (CONTENU / EVENEMENT)
            'courseTypes' => CourseType::cases(),
            // Modes événement pour le <select> conditionnel (VISIO / PRESENTIEL)
            'eventModes' => CourseEventMode::cases(),
        ]);
    }

    // ─── Édition d'une formation ─────────────────────────────────────────────

    /**
     * GET /admin/formations/{id}/edit — Édition d'une formation.
     *
     * Affiche les infos de la formation, ses modules et ses leçons.
     * Les formulaires d'ajout de module et de leçon sont des POST séparés
     * (app_admin_course_module_add et app_admin_course_lesson_add).
     */
    #[Route('/{id}/edit', name: 'edit', methods: ['GET'])]
    public function edit(int $id): Response
    {
        // findOneBy(['id' => $id]) ou on peut utiliser find($id)
        $course = $this->courseRepository->find($id);
        if ($course === null) {
            throw $this->createNotFoundException(sprintf('Formation #%d introuvable.', $id));
        }

        // Phase 3 : pour les événements, on charge les inscriptions ACTIVES uniquement
        // pour les afficher dans la section "Annulation admin" de l'édition.
        // Seuls les inscrits actifs peuvent être annulés (les CANCELLED sont déjà traités).
        // En V2, on pourrait étendre à un historique complet avec les CANCELLED visibles
        // en lecture seule pour l'audit admin.
        $enrollments = [];
        if ($course->isEvent()) {
            // findActiveEnrollmentsByCourse() retourne uniquement les inscriptions ACTIVE.
            // C'est intentionnel : on ne propose l'annulation qu'aux inscrits qui peuvent encore l'être.
            $enrollments = $this->enrollmentRepository->findActiveEnrollmentsByCourse($course);
        }

        return $this->render('admin/course/edit.html.twig', [
            'course'      => $course,
            // getModules() retourne la collection triée par orderPosition
            'modules'     => $course->getModules(),
            'levels'      => CourseLevel::cases(),
            // Types pour le sélecteur de type dans le formulaire d'édition
            'courseTypes' => CourseType::cases(),
            // Modes événement pour le sélecteur conditionnel (VISIO / PRESENTIEL)
            'eventModes'  => CourseEventMode::cases(),
            // Phase 3 : inscriptions actives (uniquement pour les EVENEMENT) pour le panel d'annulation admin
            'enrollments' => $enrollments,
        ]);
    }

    /**
     * POST /admin/formations/{id}/update — Mise à jour des infos d'une formation.
     *
     * Route séparée de GET edit pour respecter le pattern POST-Redirect-Get.
     * Appelée par le formulaire de modification dans edit.html.twig.
     * Token CSRF : 'update_course_{id}'
     */
    #[Route('/{id}/update', name: 'update', methods: ['POST'])]
    public function update(int $id, Request $request): Response
    {
        $course = $this->courseRepository->find($id);
        if ($course === null) {
            throw $this->createNotFoundException(sprintf('Formation #%d introuvable.', $id));
        }

        // ── Validation CSRF ───────────────────────────────────────────────────
        if (!$this->isCsrfTokenValid('update_course_' . $id, $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide.');
            return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
        }

        // ── Validation du titre ───────────────────────────────────────────────
        $title = trim($request->request->getString('title'));
        if ($title === '') {
            $this->addFlash('error', 'Le titre est obligatoire.');
            return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
        }

        // ── Mise à jour des champs ────────────────────────────────────────────
        // On capture l'ANCIEN titre AVANT de mettre à jour l'entité,
        // car getTitle() après setTitle() retournerait déjà la nouvelle valeur
        // et la comparaison serait toujours fausse.
        $oldTitle = $course->getTitle();
        $course->setTitle($title);

        // Si le titre a changé, on régénère le slug (en excluant la formation courante).
        // $excludeId = $course->getId() garantit qu'on ne compare pas le slug
        // de cette formation avec lui-même (slug toujours "disponible" pour elle-même).
        if ($title !== $oldTitle) {
            $course->setSlug($this->courseService->generateSlug($title, $course->getId()));
        }

        $levelValue = $request->request->getString('level', CourseLevel::BEGINNER->value);
        $course->setLevel(CourseLevel::tryFrom($levelValue) ?? CourseLevel::BEGINNER);

        // ── Mise à jour du type ───────────────────────────────────────────────
        // On permet de changer le type en édition (utile pour corriger une erreur).
        // Attention : passer de CONTENU à EVENEMENT d'une formation publiée avec
        // des inscrits est déconseillé — l'admin est responsable de la cohérence.
        $typeValue = $request->request->getString('type', CourseType::CONTENU->value);
        $type      = CourseType::tryFrom($typeValue) ?? CourseType::CONTENU;
        $course->setType($type);

        // ── Champs événement ──────────────────────────────────────────────────
        if ($type === CourseType::EVENEMENT) {
            // Hydrater les champs avant validation pour obtenir des messages d'erreur précis
            $this->hydrateEventFields($course, $request);

            $validationErrors = $this->eventValidationService->validate($course);
            if (!empty($validationErrors)) {
                foreach ($validationErrors as $error) {
                    $this->addFlash('error', $error);
                }
                return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
            }
        } else {
            // Si on repasse en type CONTENU, on efface les champs événement
            // pour ne pas conserver des données orphelines en base.
            $course->setEventMode(null);
            $course->setEventStartAt(null);
            $course->setEventEndAt(null);
            $course->setEventLocation(null);
            $course->setEventExternalUrl(null);
            $course->setCapacity(null);
        }

        $course->setSubtitle(
            trim($request->request->getString('subtitle')) ?: null
        );
        $course->setInstructorName(
            trim($request->request->getString('instructorName')) ?: null
        );

        // ── Validation du domaine vidéo avant mise à jour (sécurité BLOCANTE) ──
        // Même protection que dans new() : on refuse toute URL hors liste blanche.
        // Si le champ est vide, on efface la valeur existante (null = pas de trailer).
        $trailerVideoUrl = trim($request->request->getString('trailerVideoUrl')) ?: null;
        if ($trailerVideoUrl !== null && !$this->courseService->isAllowedVideoUrl($trailerVideoUrl)) {
            $this->addFlash('danger', sprintf(
                'URL vidéo non autorisée : seuls YouTube, Vimeo et Bunny Stream sont acceptés. URL reçue : "%s".',
                $trailerVideoUrl
            ));
            return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
        }
        $course->setTrailerVideoUrl($trailerVideoUrl);

        $course->setDescription(
            trim($request->request->getString('description')) ?: null
        );

        // ── Gestion du prix (intégration Stripe) ──────────────────────────────
        //
        // Le formulaire admin envoie le prix en euros (float, ex : "29.90").
        // On le convertit en centimes (int, ex : 2990) pour le stocker en BDD.
        //
        // Si le prix a changé (ou est nouvellement défini), on crée/met à jour
        // le Product et le Price côté Stripe.
        //
        // Note : un Price Stripe est IMMUABLE — si le prix change, StripeService
        // crée un nouveau Price et archive l'ancien. C'est transparent pour l'admin.
        $priceEurosRaw = trim($request->request->getString('priceInEuros'));
        if ($priceEurosRaw !== '') {
            // Conversion du prix euros (ex : "29.90" ou "29,90") en centimes
            // On remplace la virgule par un point pour gérer les deux formats
            $priceEuros   = (float) str_replace(',', '.', $priceEurosRaw);
            $priceInCents = (int) round($priceEuros * 100);

            // On ne crée un nouveau Price Stripe que si le prix a réellement changé
            // (évite d'accumuler des Price Stripe pour rien si l'admin re-sauvegarde sans changer)
            if ($priceInCents !== $course->getPriceInCents() || $course->getStripePriceId() === null) {
                // Mise à jour du prix en BDD
                $course->setPriceInCents($priceInCents);

                // Création/mise à jour du Product + Price Stripe
                // Note : createOrUpdateCourseProduct() ne fait PAS de flush()
                // C'est intentionnel — le flush() est fait après, une seule fois.
                try {
                    $this->stripeService->createOrUpdateCourseProduct($course);
                    $this->addFlash('info', sprintf(
                        'Prix Stripe mis à jour : %s (Price ID : %s)',
                        $course->getFormattedPrice(),
                        $course->getStripePriceId(),
                    ));
                } catch (\Stripe\Exception\ApiErrorException $e) {
                    // Erreur Stripe non bloquante : on sauvegarde quand même le prix en BDD
                    // mais on informe l'admin de l'échec Stripe
                    $this->addFlash('warning', 'Prix sauvegardé en BDD, mais la synchronisation Stripe a échoué : ' . $e->getMessage());
                }
            }
        } elseif ($course->getPriceInCents() !== null) {
            // $priceEurosRaw est vide (l'admin a vidé le champ prix) ET un prix était défini
            // → on efface le prix : la formation redevient gratuite.
            // Note : on n'archive pas le Price Stripe ici (action rare, gérée manuellement si besoin).
            $course->setPriceInCents(null);
        }

        // Pas besoin de persist() car l'entité est déjà managée par Doctrine
        // (elle a été chargée via le repository → Doctrine la suit automatiquement)
        $this->em->flush();

        $this->addFlash('success', 'Formation mise à jour.');
        return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
    }

    // ─── Ajout de module ─────────────────────────────────────────────────────

    /**
     * POST /admin/formations/{id}/modules — Ajouter un module à une formation.
     *
     * orderPosition = max(positions existantes) + 1 pour ajouter à la fin.
     * Token CSRF : 'add_module_{course.id}'
     */
    #[Route('/{id}/modules', name: 'module_add', methods: ['POST'])]
    public function moduleAdd(int $id, Request $request): Response
    {
        $course = $this->courseRepository->find($id);
        if ($course === null) {
            throw $this->createNotFoundException(sprintf('Formation #%d introuvable.', $id));
        }

        // ── Validation CSRF ───────────────────────────────────────────────────
        if (!$this->isCsrfTokenValid('add_module_' . $id, $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide.');
            return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
        }

        // ── Validation du titre de module ─────────────────────────────────────
        $title = trim($request->request->getString('moduleTitle'));
        if ($title === '') {
            $this->addFlash('error', 'Le titre du module est obligatoire.');
            return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
        }

        // ── Calcul de la position ─────────────────────────────────────────────
        // On ajoute le nouveau module à la fin (max position + 1)
        $maxPosition = 0;
        foreach ($course->getModules() as $existingModule) {
            if ($existingModule->getOrderPosition() > $maxPosition) {
                $maxPosition = $existingModule->getOrderPosition();
            }
        }

        // ── Création du module ────────────────────────────────────────────────
        $module = new CourseModule();
        $module->setTitle($title);
        $module->setOrderPosition($maxPosition + 1);

        // addModule() synchronise aussi $module->setCourse($course)
        // (voir Course::addModule())
        $course->addModule($module);

        // persist() n'est pas nécessaire sur le module car Course::addModule()
        // ajoute à la collection, et cascade: ['persist'] sur Course->modules
        // propagera le persist au moment du flush.
        // Cependant, on le fait explicitement pour plus de clarté :
        $this->em->persist($module);
        $this->em->flush();

        $this->addFlash('success', sprintf('Module "%s" ajouté.', $title));
        return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
    }

    // ─── Ajout de leçon ──────────────────────────────────────────────────────

    /**
     * POST /admin/formations/{id}/modules/{moduleId}/lessons — Ajouter une leçon.
     *
     * Crée une leçon dans un module spécifique.
     * Option B : champ videoUrl (URL iframe embed directe).
     * Token CSRF : 'add_lesson_{moduleId}'
     */
    #[Route('/{id}/modules/{moduleId}/lessons', name: 'lesson_add', methods: ['POST'])]
    public function lessonAdd(int $id, int $moduleId, Request $request): Response
    {
        // ── Récupération de la formation ─────────────────────────────────────
        $course = $this->courseRepository->find($id);
        if ($course === null) {
            throw $this->createNotFoundException(sprintf('Formation #%d introuvable.', $id));
        }

        // ── Récupération du module (qui doit appartenir à la formation) ───────
        $module = $this->moduleRepository->find($moduleId);
        if ($module === null || $module->getCourse()->getId() !== $id) {
            throw $this->createNotFoundException(
                sprintf('Module #%d introuvable dans la formation #%d.', $moduleId, $id)
            );
        }

        // ── Validation CSRF ───────────────────────────────────────────────────
        if (!$this->isCsrfTokenValid('add_lesson_' . $moduleId, $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide.');
            return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
        }

        // ── Validation du titre ───────────────────────────────────────────────
        $title = trim($request->request->getString('lessonTitle'));
        if ($title === '') {
            $this->addFlash('error', 'Le titre de la leçon est obligatoire.');
            return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
        }

        // ── Calcul de la position dans le module ──────────────────────────────
        $maxPosition = 0;
        foreach ($module->getLessons() as $existingLesson) {
            if ($existingLesson->getOrderPosition() > $maxPosition) {
                $maxPosition = $existingLesson->getOrderPosition();
            }
        }

        // ── Création de la leçon ──────────────────────────────────────────────
        $lesson = new Lesson();
        $lesson->setTitle($title);
        $lesson->setOrderPosition($maxPosition + 1);

        // Option B : URL iframe directe (YouTube, Vimeo, Bunny Stream)
        // ── Validation du domaine vidéo (sécurité BLOCANTE) ──────────────────
        // Même logique que pour trailerVideoUrl : on refuse les URL hors
        // liste blanche avant tout setVideoUrl() pour ne pas injecter
        // un src="" arbitraire dans l'iframe de la leçon.
        $videoUrl = trim($request->request->getString('videoUrl'));
        if ($videoUrl !== '') {
            if (!$this->courseService->isAllowedVideoUrl($videoUrl)) {
                $this->addFlash('danger', sprintf(
                    'URL vidéo non autorisée : seuls YouTube, Vimeo et Bunny Stream sont acceptés. URL reçue : "%s".',
                    $videoUrl
                ));
                return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
            }
            $lesson->setVideoUrl($videoUrl);
        }

        // Durée en secondes (optionnelle — peut être renseignée plus tard)
        $durationSeconds = $request->request->getInt('durationSeconds', 0);
        if ($durationSeconds > 0) {
            $lesson->setDurationSeconds($durationSeconds);
        }

        // isFreePreview — case à cocher dans le formulaire
        // getInt() retourne 0 si absent, '1' si coché
        $isFreePreview = $request->request->getBoolean('isFreePreview', false);
        $lesson->setIsFreePreview($isFreePreview);

        // addLesson() synchronise $lesson->setModule($module) automatiquement
        $module->addLesson($lesson);
        $this->em->persist($lesson);
        $this->em->flush();

        $this->addFlash('success', sprintf('Leçon "%s" ajoutée.', $title));
        return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
    }

    // ─── Méthodes privées utilitaires ────────────────────────────────────────

    /**
     * Parse une valeur soumise par un <input type="datetime-local"> en DateTime.
     *
     * Le format standard est 'Y-m-d\TH:i' (ex : "2026-06-28T14:00").
     * Certains navigateurs ou outils de test envoient le format avec secondes
     * 'Y-m-d\TH:i:s' (ex : "2026-06-28T14:00:00"). On essaie les deux.
     *
     * Retourne null si aucun format ne correspond — la règle 4 du service
     * de validation remontera alors "date obligatoire" avec un message clair.
     *
     * @param string $raw Valeur brute du champ HTML datetime-local
     * @return \DateTime|null DateTime en cas de succès, null si format non reconnu
     */
    private function parseDatetimeLocal(string $raw): ?\DateTime
    {
        // Format standard de <input type="datetime-local"> sans secondes
        $dt = \DateTime::createFromFormat('Y-m-d\TH:i', $raw);
        if ($dt !== false) {
            return $dt;
        }

        // Certains navigateurs non-standard ou les outils de test (curl, Postman)
        // peuvent envoyer le format avec secondes — on essaie en repli.
        $dt = \DateTime::createFromFormat('Y-m-d\TH:i:s', $raw);
        if ($dt !== false) {
            return $dt;
        }

        // Format non reconnu → null (le service de validation signalera l'erreur)
        return null;
    }

    /**
     * Hydrate les champs événement d'un Course depuis la requête HTTP.
     *
     * Méthode extraite pour éviter la duplication entre new() et update().
     * Elle ne fait PAS de validation — c'est le rôle de CourseEventValidationService.
     *
     * Champs traités :
     *   - eventMode      : valeur POST 'eventMode' → CourseEventMode enum (nullable)
     *   - eventStartAt   : valeur POST 'eventStartAt' → DateTime (nullable)
     *   - eventEndAt     : valeur POST 'eventEndAt'   → DateTime (nullable)
     *   - eventLocation  : valeur POST 'eventLocation' → string (nullable)
     *   - eventExternalUrl : valeur POST 'eventExternalUrl' → string (nullable)
     *   - capacity       : valeur POST 'capacity' → int positif (nullable)
     *
     * Format attendu pour les dates : 'Y-m-d\TH:i' (format natif de l'input HTML datetime-local).
     * Exemple : "2026-06-28T14:00" → new \DateTime('2026-06-28T14:00').
     */
    private function hydrateEventFields(Course $course, Request $request): void
    {
        // ── Mode (VISIO / PRESENTIEL) ─────────────────────────────────────────
        $eventModeValue = $request->request->getString('eventMode');
        $course->setEventMode(
            // tryFrom() retourne null si la valeur est vide ou invalide → champ vide autorisé
            CourseEventMode::tryFrom($eventModeValue)
        );

        // ── Date de début ─────────────────────────────────────────────────────
        $startRaw = trim($request->request->getString('eventStartAt'));
        if ($startRaw !== '') {
            $course->setEventStartAt($this->parseDatetimeLocal($startRaw));
        } else {
            $course->setEventStartAt(null);
        }

        // ── Date de fin ───────────────────────────────────────────────────────
        $endRaw = trim($request->request->getString('eventEndAt'));
        if ($endRaw !== '') {
            $course->setEventEndAt($this->parseDatetimeLocal($endRaw));
        } else {
            $course->setEventEndAt(null);
        }

        // ── Lieu (présentiel) ─────────────────────────────────────────────────
        $course->setEventLocation(
            trim($request->request->getString('eventLocation')) ?: null
        );

        // ── Lien de connexion (visio) ─────────────────────────────────────────
        $course->setEventExternalUrl(
            trim($request->request->getString('eventExternalUrl')) ?: null
        );

        // ── Capacité ──────────────────────────────────────────────────────────
        $capacityRaw = trim($request->request->getString('capacity'));
        if ($capacityRaw !== '') {
            $capacity = (int) $capacityRaw;
            // On refuse une capacité nulle ou négative — null = illimité
            $course->setCapacity($capacity > 0 ? $capacity : null);
        } else {
            $course->setCapacity(null);
        }
    }

    // ─── Publication d'une formation ──────────────────────────────────────────

    /**
     * POST /admin/formations/{id}/publish — Publier une formation.
     *
     * Met isPublished = true, et publishedAt = now() à la PREMIÈRE publication.
     * L'action inverse est unpublish(), juste en dessous.
     * Token CSRF : 'publish_course_{id}'
     *
     * En V2, ajouter une validation préalable :
     *   - Au moins 1 module avec 1 leçon
     *   - Titre + description renseignés
     */
    #[Route('/{id}/publish', name: 'publish', methods: ['POST'])]
    public function publish(int $id, Request $request): Response
    {
        $course = $this->courseRepository->find($id);
        if ($course === null) {
            throw $this->createNotFoundException(sprintf('Formation #%d introuvable.', $id));
        }

        // ── Validation CSRF ───────────────────────────────────────────────────
        if (!$this->isCsrfTokenValid('publish_course_' . $id, $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide.');
            return $this->redirectToRoute('app_admin_course_index');
        }

        // ── Déjà publiée → idempotent ──────────────────────────────────────
        if ($course->isPublished()) {
            $this->addFlash('info', 'Cette formation est déjà publiée.');
            return $this->redirectToRoute('app_admin_course_index');
        }

        // ── Validation pré-publication selon le type ───────────────────────
        // Pour les formations EVENEMENT : validation des champs événement obligatoires
        if ($course->isEvent()) {
            $validationErrors = $this->eventValidationService->validate($course);
            if (!empty($validationErrors)) {
                foreach ($validationErrors as $error) {
                    $this->addFlash('error', $error);
                }
                return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
            }
        } else {
            // Pour les formations CONTENU : au moins 1 module contenant au moins 1 leçon.
            //
            // Le template edit.html.twig bloque déjà le bouton "Publier" visuellement,
            // mais cette guard PHP est indispensable contre un appel HTTP direct
            // (ex : curl POST avec un token CSRF valide obtenu légitimement).
            // Sans elle, une formation CONTENU sans contenu serait publiée et
            // apparaîtrait dans le catalogue avec une page vide côté membre.
            $hasLesson = false;
            foreach ($course->getModules() as $module) {
                if (!$module->getLessons()->isEmpty()) {
                    $hasLesson = true;
                    break;
                }
            }
            if (!$hasLesson) {
                $this->addFlash('error', 'Impossible de publier : ajoutez au moins 1 module avec 1 leçon avant de publier.');
                return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
            }
        }

        // ── Publication ───────────────────────────────────────────────────────
        $course->setIsPublished(true);
        // La date de première publication reste figée quand une formation retirée
        // du site est remise en ligne (règle écrite dans l'entité Course).
        if ($course->getPublishedAt() === null) {
            $course->setPublishedAt(new \DateTime());
        }

        // Pas de persist() nécessaire (entité managée par Doctrine)
        $this->em->flush();

        $this->addFlash('success', sprintf('Formation "%s" publiée.', $course->getTitle()));
        return $this->redirectToRoute('app_admin_course_index');
    }

    // ─── Retrait du site ──────────────────────────────────────────────────────

    /**
     * POST /admin/formations/{id}/unpublish — Retirer une formation du site.
     *
     * L'inverse de publish() : la formation repasse en brouillon, rien n'est
     * supprimé. Les règles (ce que gardent les inscrits, le refus pour un
     * événement à venir qui a des inscrits) sont dans CourseService::unpublish().
     * Token CSRF : 'unpublish_course_{id}'
     */
    #[Route('/{id}/unpublish', name: 'unpublish', methods: ['POST'])]
    public function unpublish(int $id, Request $request): Response
    {
        $course = $this->courseRepository->find($id);
        if ($course === null) {
            throw $this->createNotFoundException(sprintf('Formation #%d introuvable.', $id));
        }

        // ── Validation CSRF ───────────────────────────────────────────────────
        if (!$this->isCsrfTokenValid('unpublish_course_' . $id, $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide.');
            return $this->redirectToRoute('app_admin_course_index');
        }

        // ── Déjà retirée → idempotent (double clic, onglet resté ouvert) ──────
        if (!$course->isPublished()) {
            $this->addFlash('info', 'Cette formation n\'est déjà plus sur le site.');
            return $this->redirectToRoute('app_admin_course_index');
        }

        // ── Délégation au service ─────────────────────────────────────────────
        try {
            $keptEnrollments = $this->courseService->unpublish($course);
        } catch (\LogicException $e) {
            // Événement à venir avec des inscrits : on ouvre sa fiche, c'est là
            // que se trouve le bouton d'annulation.
            $this->addFlash('error', $e->getMessage());
            return $this->redirectToRoute('app_admin_course_edit', ['id' => $id]);
        }

        $this->addFlash('success', sprintf(
            'Formation « %s » retirée du site. Inscriptions conservées : %d.',
            $course->getTitle(),
            $keptEnrollments,
        ));
        return $this->redirectToRoute('app_admin_course_index');
    }
}
