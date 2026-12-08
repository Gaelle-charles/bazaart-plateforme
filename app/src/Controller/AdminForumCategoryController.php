<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\ForumCategoryColor;
use App\Repository\ForumCategoryRepository;
use App\Service\ForumService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin — couleur des catégories du forum.
 *
 * Par défaut, chaque catégorie reçoit une couleur du kit automatiquement
 * (selon sa position). Cet écran permet à l'admin d'en choisir une autre,
 * parmi les couleurs du kit uniquement, ou de revenir à l'automatique.
 *
 * Le contrôleur ne fait qu'aiguiller : la validation et l'enregistrement sont
 * dans ForumService::setCategoryColor() (pas de logique métier ici).
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/forum/categories')]
class AdminForumCategoryController extends AbstractController
{
    public function __construct(
        private readonly ForumCategoryRepository $categoryRepository,
        private readonly ForumService $forumService,
    ) {
    }

    #[Route('', name: 'app_admin_forum_categories', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/forum_categories.html.twig', [
            // Toutes les catégories, y compris les inactives : l'admin doit
            // pouvoir préparer la couleur d'une catégorie avant de l'activer.
            'categories' => $this->categoryRepository->findBy([], ['orderPosition' => 'ASC']),
            'colors'     => ForumCategoryColor::cases(),
        ]);
    }

    #[Route('/{id}/color', name: 'app_admin_forum_categories_color', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function updateColor(int $id, Request $request): Response
    {
        // Jeton CSRF propre à chaque catégorie : un formulaire ne peut pas
        // servir à modifier une autre catégorie que la sienne.
        if (!$this->isCsrfTokenValid('forum_category_color_' . $id, (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide. Rechargez la page et réessayez.');

            return $this->redirectToRoute('app_admin_forum_categories');
        }

        $category = $this->categoryRepository->find($id);
        if ($category === null) {
            throw $this->createNotFoundException('Catégorie introuvable.');
        }

        $saved = $this->forumService->setCategoryColor($category, (string) $request->request->get('color', ''));

        if ($saved) {
            $this->addFlash('success', sprintf('Couleur de « %s » mise à jour.', $category->getName()));
        } else {
            $this->addFlash('error', 'Cette couleur ne fait pas partie du kit.');
        }

        return $this->redirectToRoute('app_admin_forum_categories');
    }
}
