<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\ContactSubject;
use App\Service\ContactService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page de contact : un seul formulaire pour toutes les demandes.
 *
 * Le sujet se choisit dans une liste déroulante (enum ContactSubject). La page
 * Accompagnement renvoie ici avec ?sujet=accompagnement, ce qui présélectionne
 * le sujet : c'est le même formulaire, pas un second à maintenir.
 *
 * Le contrôleur reste fin : la validation et l'envoi sont dans ContactService.
 */
class ContactController extends AbstractController
{
    public function __construct(private readonly ContactService $contactService)
    {
    }

    /**
     * GET  /contact : affiche le formulaire.
     * POST /contact : valide, envoie, puis redirige (schéma « Post/Redirect/Get » :
     * après un envoi réussi on redirige, pour qu'un rechargement de page ne
     * renvoie pas le message une deuxième fois).
     */
    #[Route('/contact', name: 'app_contact', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        // Sujet présélectionné par l'URL (?sujet=accompagnement). tryFrom()
        // renvoie null pour une valeur inconnue : la liste reste alors sur « Choisir ».
        $data = [
            'name'         => '',
            'email'        => '',
            'organization' => '',
            'subject'      => ContactSubject::tryFrom((string) $request->query->get('sujet', '')),
            'message'      => '',
        ];
        $errors = [];

        if ($request->isMethod('POST')) {
            // Jeton CSRF : prouve que le formulaire vient bien de notre page.
            if (!$this->isCsrfTokenValid('contact', (string) $request->request->get('_token'))) {
                $errors['_form'] = 'La page a expiré. Recharge-la et renvoie ton message.';
            }

            $result = $this->contactService->validate($request->request->all());
            $data   = $result['data'];
            $errors += $result['errors'];

            // « Pot de miel » : un champ invisible pour un humain. Un robot qui
            // remplit tous les champs se trahit ; on fait alors comme si tout
            // s'était bien passé, sans rien envoyer.
            $isBot = trim((string) $request->request->get('website', '')) !== '';

            if ($errors === []) {
                if ($isBot || $this->contactService->send($data)) {
                    $this->addFlash('contact_success', 'Message envoyé. On te répond dès que possible.');

                    return $this->redirectToRoute('app_contact');
                }
                $errors['_form'] = 'L\'envoi a échoué. Réessaie dans un instant, ou écris-nous directement par e-mail.';
            }
        }

        return $this->render('contact/index.html.twig', [
            'data'     => $data,
            'errors'   => $errors,
            'subjects' => ContactSubject::cases(),
        ], new Response(null, $errors === [] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
