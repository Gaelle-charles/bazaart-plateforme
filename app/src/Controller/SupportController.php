<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * SupportController — l'espace « Accompagnement » (Hub 02 · Ingénierie culturelle).
 *
 * Page PUBLIQUE et purement éditoriale : aucun accès à la base, le texte est
 * dans le gabarit. (« Support » = « accompagnement » : le code est en anglais,
 * l'adresse et le contenu restent en français.)
 *
 * Le nom de route commence par « app_support » : base.html.twig en déduit
 * <body data-space="accompagnement"> (Sauge, encre Marine, picto prise).
 */
class SupportController extends AbstractController
{
    #[Route('/accompagnement', name: 'app_support_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('support/index.html.twig');
    }
}
