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
}
