<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\Atelier\ApplicationFormData;
use App\DTO\Atelier\ApplicationNotesData;
use App\Entity\OpportunityApplication;
use App\Entity\User;
use App\Enum\ApplicationStage;
use App\Repository\OpportunityApplicationRepository;
use App\Security\Voter\AtelierVoter;
use App\Service\Atelier\AtelierOverview;
use App\Service\Atelier\AtelierService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * « Mon atelier » : l'outil d'organisation des artistes (ADR-0040, lot 1).
 *
 * Contrôleur volontairement fin (convention CLAUDE.md) : chaque action
 *   1. vérifie le jeton CSRF (toutes les actions POST) ;
 *   2. vérifie les droits avec AtelierVoter (la candidature appartient-elle à
 *      l'artiste connecté ?) ;
 *   3. valide les données avec un DTO ;
 *   4. délègue à AtelierService (écritures) ou AtelierOverview (lectures).
 *
 * Deux sortes de jetons CSRF :
 *   - formulaires classiques : un jeton par candidature et par usage
 *     ('atelier_application_{id}'), envoyé dans le champ _token ;
 *   - appels fetch() d'atelier.js (glisser-déposer, notes) : un jeton unique
 *     'atelier_ajax', posé dans <meta name="atelier-csrf"> et renvoyé dans
 *     l'en-tête X-CSRF-Token (même principe que l'Espace projets).
 *
 * Toute la section exige AtelierVoter::ACCESS (artistes, et admins par la
 * hiérarchie des rôles). Le paramètre {id} est converti en entité par Symfony
 * (MapEntity implicite) : une candidature inexistante répond 404.
 */
#[Route('/atelier', name: 'app_atelier_')]
#[IsGranted(AtelierVoter::ACCESS)]
final class AtelierController extends AbstractController
{
    private const string AJAX_CSRF_ID = 'atelier_ajax';

    public function __construct(
        private readonly AtelierService $atelier,
        private readonly AtelierOverview $overview,
    ) {}

    // ─── Pages ─────────────────────────────────────────────────────────────

    /**
     * Vue d'ensemble : échéances proches, candidatures par étape, checklist
     * « Bien démarrer » et, à la première visite, la visite guidée.
     */
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $user      = $this->currentUser();
        $checklist = $this->overview->checklist($user);

        return $this->render('atelier/index.html.twig', [
            'overview'         => $this->overview->overview($user),
            'checklist'        => $checklist,
            'checklistVisible' => $this->overview->isChecklistVisible($user, $checklist),
            'openStages'       => ApplicationStage::openStages(),
            'showTour'         => $user->getAtelierTourSeenAt() === null,
        ]);
    }

    /**
     * Candidatures : Kanban sur ordinateur, liste groupée par étape sur mobile
     * (les deux sont dans la page, le CSS choisit selon la largeur d'écran).
     *
     * Filtre facultatif ?origine=bazaart|exterieure.
     */
    #[Route('/candidatures', name: 'applications', methods: ['GET'])]
    public function applications(Request $request): Response
    {
        $user   = $this->currentUser();
        $origin = $request->query->getString('origine');
        if (!\in_array($origin, [OpportunityApplicationRepository::ORIGIN_BAZAART, OpportunityApplicationRepository::ORIGIN_EXTERNAL], true)) {
            $origin = null;
        }

        return $this->render('atelier/applications.html.twig', [
            'board'      => $this->overview->board($user, $origin),
            'origin'     => $origin,
            'stages'     => ApplicationStage::cases(),
            'openStages'   => ApplicationStage::openStages(),
            'closedStages' => ApplicationStage::closedStages(),
            'today'        => $this->overview->today(),
            'showTour'   => $user->getAtelierTourSeenAt() === null,
        ]);
    }

    /**
     * Formulaire « Candidature extérieure » : un appel trouvé hors de Bazaart.
     */
    #[Route('/candidatures/nouvelle', name: 'application_new', methods: ['GET', 'POST'])]
    public function newApplication(Request $request): Response
    {
        $data   = new ApplicationFormData();
        $errors = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('atelier_application_new', (string) $request->request->get('_token'))) {
                $this->flashInvalidToken();

                return $this->redirectToRoute('app_atelier_application_new');
            }

            $data   = ApplicationFormData::fromRequest($request);
            $errors = $data->validate(external: true);

            if ($errors === []) {
                $application = $this->atelier->createExternal($this->currentUser(), $data);
                $this->addFlash('success', 'Candidature ajoutée à ton atelier.');

                return $this->redirectToRoute('app_atelier_application_show', ['id' => $application->getId()]);
            }
        }

        return $this->render('atelier/application_new.html.twig', [
            'data'   => $data,
            'errors' => $errors,
            'stages' => ApplicationStage::cases(),
        ], new Response(status: $errors === [] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * Fiche de travail d'une candidature : étape, date limite, notes enregistrées
     * automatiquement, rappel de l'opportunité.
     */
    #[Route('/candidatures/{id}', name: 'application_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(OpportunityApplication $application): Response
    {
        $this->denyAccessUnlessGranted(AtelierVoter::EDIT, $application);

        return $this->renderShow($application, ApplicationFormData::fromApplication($application), []);
    }

    // ─── Actions des formulaires ───────────────────────────────────────────

    /**
     * Enregistre la fiche de travail (étape, date limite, et pour une candidature
     * extérieure : titre, organisme, lien).
     */
    #[Route('/candidatures/{id}/modifier', name: 'application_update', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function update(OpportunityApplication $application, Request $request): Response
    {
        $this->denyAccessUnlessGranted(AtelierVoter::EDIT, $application);

        if (!$this->isApplicationTokenValid($application, $request)) {
            $this->flashInvalidToken();

            return $this->redirectToRoute('app_atelier_application_show', ['id' => $application->getId()]);
        }

        $data   = ApplicationFormData::fromRequest($request);
        $errors = $data->validate($application->isExternal());
        if ($errors !== []) {
            return $this->renderShow($application, $data, $errors);
        }

        $this->atelier->updateDetails($application, $data);
        $this->addFlash('success', 'Fiche enregistrée.');

        return $this->redirectToRoute('app_atelier_application_show', ['id' => $application->getId()]);
    }

    /**
     * Changement d'étape depuis la liste mobile : le menu déroulant de chaque
     * carte envoie ce formulaire (automatiquement avec JavaScript, avec le bouton
     * « OK » sans JavaScript).
     */
    #[Route('/candidatures/{id}/etape', name: 'application_stage', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function changeStage(OpportunityApplication $application, Request $request): RedirectResponse
    {
        $this->denyAccessUnlessGranted(AtelierVoter::EDIT, $application);

        if (!$this->isApplicationTokenValid($application, $request)) {
            $this->flashInvalidToken();

            return $this->redirectBack($request);
        }

        $stage = ApplicationStage::tryFrom((string) $request->request->get('stage'));
        if ($stage === null) {
            $this->addFlash('error', 'Cette étape n\'existe pas.');

            return $this->redirectBack($request);
        }

        $this->atelier->changeStage($application, $stage);
        $this->addFlash('success', sprintf('« %s » est passée à l\'étape « %s ».', $application->getDisplayTitle(), $stage->label()));

        return $this->redirectBack($request);
    }

    /**
     * Supprime une candidature. Pour une opportunité du catalogue, c'est
     * l'équivalent de retirer le cœur.
     *
     * La confirmation est faite dans la page (bloc « Supprimer » à déplier) :
     * on arrive ici seulement après le clic sur le bouton de confirmation.
     */
    #[Route('/candidatures/{id}/supprimer', name: 'application_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(OpportunityApplication $application, Request $request): RedirectResponse
    {
        $this->denyAccessUnlessGranted(AtelierVoter::EDIT, $application);

        if (!$this->isCsrfTokenValid('atelier_delete_' . $application->getId(), (string) $request->request->get('_token'))) {
            $this->flashInvalidToken();

            return $this->redirectToRoute('app_atelier_application_show', ['id' => $application->getId()]);
        }

        $title = $application->getDisplayTitle();
        $this->atelier->remove($application);
        $this->addFlash('success', sprintf('« %s » a été retirée de ton atelier.', $title));

        return $this->redirectToRoute('app_atelier_applications');
    }

    /** Visite guidée terminée ou passée : elle ne s'affichera plus. */
    #[Route('/visite-guidee/vue', name: 'tour_seen', methods: ['POST'])]
    public function tourSeen(Request $request): Response
    {
        $valid = $request->isXmlHttpRequest()
            ? $this->isAjaxCsrfValid($request)
            : $this->isCsrfTokenValid('atelier_tour', (string) $request->request->get('_token'));

        if (!$valid) {
            return $request->isXmlHttpRequest()
                ? $this->jsonError('Jeton de sécurité expiré : recharge la page.', Response::HTTP_FORBIDDEN)
                : $this->redirectToRoute('app_atelier_index');
        }

        $this->atelier->markTourSeen($this->currentUser());

        return $request->isXmlHttpRequest()
            ? new JsonResponse(['ok' => true])
            : $this->redirectToRoute('app_atelier_index');
    }

    /** Masque la checklist « Bien démarrer » de la vue d'ensemble. */
    #[Route('/bien-demarrer/masquer', name: 'checklist_hide', methods: ['POST'])]
    public function hideChecklist(Request $request): RedirectResponse
    {
        if ($this->isCsrfTokenValid('atelier_checklist', (string) $request->request->get('_token'))) {
            $this->atelier->hideChecklist($this->currentUser());
        } else {
            $this->flashInvalidToken();
        }

        return $this->redirectToRoute('app_atelier_index');
    }

    // ─── Appels JavaScript (fetch) ─────────────────────────────────────────

    /**
     * Glisser-déposer du Kanban. Corps JSON : {"stage": "submitted", "orderedIds": [12, 7, 3]}.
     * Réponse : {"ok": true, "stage": "...", "stageLabel": "..."}.
     */
    #[Route('/candidatures/{id}/deplacer', name: 'application_move', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function move(OpportunityApplication $application, Request $request): JsonResponse
    {
        if (!$this->isAjaxCsrfValid($request)) {
            return $this->jsonError('Jeton de sécurité expiré : recharge la page.', Response::HTTP_FORBIDDEN);
        }
        // Après le jeton : un 403 « pas ta candidature » ne doit pas être
        // atteignable sans un jeton valide.
        if (!$this->isGranted(AtelierVoter::EDIT, $application)) {
            return $this->jsonError('Cette candidature n\'est pas la tienne.', Response::HTTP_FORBIDDEN);
        }

        try {
            $payload = $request->toArray();
        } catch (\Throwable) {
            return $this->jsonError('Requête illisible.');
        }

        $stage = ApplicationStage::tryFrom(\is_string($payload['stage'] ?? null) ? $payload['stage'] : '');
        if ($stage === null) {
            return $this->jsonError('Cette étape n\'existe pas.');
        }

        // On ne garde que des entiers positifs : le reste est ignoré sans erreur.
        $orderedIds = [];
        foreach (\is_array($payload['orderedIds'] ?? null) ? $payload['orderedIds'] : [] as $id) {
            if (\is_int($id) && $id > 0) {
                $orderedIds[] = $id;
            } elseif (\is_string($id) && ctype_digit($id)) {
                $orderedIds[] = (int) $id;
            }
        }

        $this->atelier->moveOnBoard($application, $stage, $orderedIds);

        return new JsonResponse(['ok' => true, 'stage' => $stage->value, 'stageLabel' => $stage->label()]);
    }

    /**
     * Notes de la fiche de travail.
     *   - fetch() d'atelier.js (enregistrement automatique) : JSON {"notes": "..."} → JSON ;
     *   - formulaire sans JavaScript : champ notes → redirection vers la fiche.
     */
    #[Route('/candidatures/{id}/notes', name: 'application_notes', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function notes(OpportunityApplication $application, Request $request): Response
    {
        $isAjax = $request->isXmlHttpRequest();

        $valid = $isAjax
            ? $this->isAjaxCsrfValid($request)
            : $this->isApplicationTokenValid($application, $request);
        if (!$valid) {
            if ($isAjax) {
                return $this->jsonError('Jeton de sécurité expiré : recharge la page avant de continuer à écrire.', Response::HTTP_FORBIDDEN);
            }
            $this->flashInvalidToken();

            return $this->redirectToRoute('app_atelier_application_show', ['id' => $application->getId()]);
        }

        if (!$this->isGranted(AtelierVoter::EDIT, $application)) {
            throw $this->createAccessDeniedException();
        }

        try {
            $data = ApplicationNotesData::fromRequest($request);
        } catch (\Throwable) {
            // Sans JavaScript, on ne renvoie pas du JSON brut au navigateur :
            // message d'erreur et retour sur la fiche, comme pour les autres cas.
            if ($isAjax) {
                return $this->jsonError('Requête illisible.');
            }
            $this->addFlash('error', 'Les notes n\'ont pas pu être lues. Réessaie.');

            return $this->redirectToRoute('app_atelier_application_show', ['id' => $application->getId()]);
        }

        $errors = $data->validate();
        if ($errors !== []) {
            if ($isAjax) {
                return $this->jsonError($errors[0], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash('error', $errors[0]);

            return $this->redirectToRoute('app_atelier_application_show', ['id' => $application->getId()]);
        }

        $this->atelier->saveNotes($application, $data->notes);

        if ($isAjax) {
            return new JsonResponse(['ok' => true, 'savedAt' => $this->overview->localNow()->format('H:i')]);
        }

        $this->addFlash('success', 'Notes enregistrées.');

        return $this->redirectToRoute('app_atelier_application_show', ['id' => $application->getId()]);
    }

    // ─── Outils internes ───────────────────────────────────────────────────

    /**
     * Affiche la fiche de travail, avec ou sans erreurs de validation.
     *
     * @param list<string> $errors
     */
    private function renderShow(OpportunityApplication $application, ApplicationFormData $data, array $errors): Response
    {
        return $this->render('atelier/application_show.html.twig', [
            'application' => $application,
            'data'        => $data,
            'errors'      => $errors,
            'stages'      => ApplicationStage::cases(),
            'today'       => $this->overview->today(),
        ], new Response(status: $errors === [] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function currentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /** Jeton des formulaires d'une candidature (fiche, étape, notes sans JS). */
    private function isApplicationTokenValid(OpportunityApplication $application, Request $request): bool
    {
        return $this->isCsrfTokenValid('atelier_application_' . $application->getId(), (string) $request->request->get('_token'));
    }

    private function isAjaxCsrfValid(Request $request): bool
    {
        return $this->isCsrfTokenValid(self::AJAX_CSRF_ID, (string) $request->headers->get('X-CSRF-Token', ''));
    }

    /**
     * Retour à la page d'où vient le formulaire (liste filtrée, vue d'ensemble).
     *
     * Le champ _back n'est accepté que s'il pointe DANS l'atelier : sinon un lien
     * piégé pourrait renvoyer l'artiste vers un autre site après son action
     * (« redirection ouverte »).
     */
    private function redirectBack(Request $request): RedirectResponse
    {
        $back = (string) $request->request->get('_back', '');
        if (str_starts_with($back, '/atelier') && !str_contains($back, '//') && !str_contains($back, '\\')) {
            return $this->redirect($back);
        }

        return $this->redirectToRoute('app_atelier_applications');
    }

    private function flashInvalidToken(): void
    {
        $this->addFlash('error', 'Jeton de sécurité expiré : recharge la page puis réessaie.');
    }

    private function jsonError(string $message, int $status = Response::HTTP_BAD_REQUEST): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'error' => $message], $status);
    }
}
