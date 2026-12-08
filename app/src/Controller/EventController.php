<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\EventAgendaService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * EventController — l'espace « Événements » (Hub 01 · Programmation).
 *
 * Page PUBLIQUE (cf. config/packages/security.yaml, règle ^/evenements) :
 * un visiteur doit pouvoir consulter l'agenda sans créer de compte, comme
 * pour le catalogue /formations.
 *
 * Contrôleur volontairement « fin » : il ne contient aucune logique métier.
 * Toute la construction de l'agenda est dans EventAgendaService.
 *
 * Le nom de route commence par « app_event » : c'est ce préfixe que
 * base.html.twig reconnaît pour poser <body data-space="evenements">
 * (Bleu Caraïbe, encre Marine, picto verres) et allumer la pilule du menu.
 */
class EventController extends AbstractController
{
    #[Route('/evenements', name: 'app_event_index', methods: ['GET'])]
    public function index(EventAgendaService $agenda): Response
    {
        return $this->render('event/index.html.twig', [
            // Liste d'AgendaItem triée par date (événements + lives à venir).
            'agenda' => $agenda->getUpcoming(),
        ]);
    }

    /**
     * Fiche d'un événement : /evenements/{slug}.
     *
     * Un événement est enregistré comme une formation de type EVENEMENT : la
     * fiche (dates, lieu, places restantes, inscription) est donc déjà construite
     * par CourseController::show(). Plutôt que de recopier ce code, on lui
     * TRANSMET la requête (forward) : même page, mais à une adresse en
     * /evenements/… et dans la couleur de l'espace Événements.
     * Le paramètre eventPage: true lui indique qu'on vient de la bonne adresse.
     */
    #[Route('/evenements/{slug}', name: 'app_event_show', methods: ['GET'])]
    public function show(string $slug): Response
    {
        return $this->forward(CourseController::class . '::show', [
            'slug'      => $slug,
            'eventPage' => true,
            // forward() crée une requête interne SANS nom de route. Les gabarits
            // s'en servent pour allumer la pilule « Événements » du menu et choisir
            // la couleur de l'espace : on le transmet donc explicitement.
            '_route'    => 'app_event_show',
        ]);
    }
}
