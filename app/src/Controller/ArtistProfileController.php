<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Enum\Country;
use App\Repository\ArtistProfileRepository;
use App\Repository\DisciplineRepository;
use App\Security\Voter\FreemiumVoter;
use App\Security\Voter\MatchingVoter;
use App\Service\ArtistProfileService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Gère les pages liées au profil artiste.
 * #[IsGranted('ROLE_USER')] = toutes les routes de ce controller nécessitent d'être connecté.
 *
 * ADR-0046 (D6) : son propre profil artiste (show, edit) est réservé aux comptes qui
 * ont droit au matching (MatchingVoter::MATCHING_FORM). Une structure validée ou une
 * demande de compte structure est renvoyée vers le tableau de bord : sans cette garde,
 * edit() créerait un profil artiste pour n'importe quel compte connecté. L'annuaire
 * et les profils publics des autres (directory, publicShow) ne changent pas.
 */
#[IsGranted('ROLE_USER')]
#[Route('/profile/artist', name: 'app_artist_profile_')]
class ArtistProfileController extends AbstractController
{
    public function __construct(
        private readonly ArtistProfileService $profileService,
        private readonly ArtistProfileRepository $profileRepository,
        // Injecté pour alimenter la liste des disciplines dans le formulaire d'édition
        // et les filtres de l'annuaire (prêt pour V1).
        private readonly DisciplineRepository $disciplineRepository,
    ) {}

    /**
     * Affiche le profil artiste de l'utilisateur connecté.
     * Si il n'a pas encore de profil, redirige vers la page d'édition.
     */
    #[Route('', name: 'show')]
    public function show(): Response
    {
        // ADR-0046 : pas de profil artiste pour un compte structure.
        $denied = $this->denyStructureAccounts();
        if ($denied !== null) {
            return $denied;
        }

        /** @var User $user */
        $user = $this->getUser();
        $profile = $user->getArtistProfile();

        // Pas encore de profil → on invite à en créer un
        if ($profile === null) {
            $this->addFlash('info', 'Complétez votre profil artiste pour apparaître dans l\'annuaire.');
            return $this->redirectToRoute('app_artist_profile_edit');
        }

        return $this->render('artist_profile/show.html.twig', [
            'profile' => $profile,
        ]);
    }

    /**
     * Formulaire de création / modification du profil artiste.
     * GET  → affiche le formulaire pré-rempli si un profil existe déjà.
     * POST → traite les données soumises.
     */
    #[Route('/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Request $request): Response
    {
        // ADR-0046 : pas de profil artiste pour un compte structure (avant le CSRF :
        // un POST ne doit rien créer).
        $denied = $this->denyStructureAccounts();
        if ($denied !== null) {
            return $denied;
        }

        /** @var User $user */
        $user = $this->getUser();
        $profile = $user->getArtistProfile();

        if ($request->isMethod('POST')) {
            // Validation CSRF — protège contre les modifications forgées depuis un autre site
            // (attaque Cross-Site Request Forgery : un site tiers qui soumet le formulaire
            // au nom de l'utilisateur connecté sans son consentement).
            // Le token '_token' doit être présent dans le formulaire Twig via csrf_token('artist_profile_edit').
            if (!$this->isCsrfTokenValid('artist_profile_edit', $request->request->get('_token'))) {
                $this->addFlash('error', 'Token de sécurité invalide. Veuillez réessayer.');
                return $this->redirectToRoute('app_artist_profile_edit');
            }

            // Récupère le fichier avatar s'il a été envoyé
            // files->get() retourne null si aucun fichier n'a été uploadé
            $avatarFile = $request->files->get('avatar');

            $this->profileService->saveProfile(
                $user,
                $request->request->all(), // tous les champs texte du formulaire
                $avatarFile
            );

            $this->addFlash('success', 'Profil mis à jour avec succès.');
            return $this->redirectToRoute('app_artist_profile_show');
        }

        // Charge toutes les disciplines disponibles triées alphabétiquement.
        // Elles sont passées au template pour construire la grille de checkboxes.
        $allDisciplines = $this->disciplineRepository->findBy([], ['name' => 'ASC']);

        return $this->render('artist_profile/edit.html.twig', [
            'profile'        => $profile,        // null si nouveau profil, objet si existant
            'allDisciplines' => $allDisciplines, // pour la section "Disciplines artistiques"
            // Liste des pays regroupés par optgroup pour le <select> de localisation.
            // casesGroupedFr() retourne array<string, list<Country>> :
            //   'France et Outre-mer' → [France, Guadeloupe, Guyane, ...]
            //   'Europe'              → [Albanie, Allemagne, ...]
            // Le template artist_profile/edit.html.twig itère sur ces groupes
            // pour rendre des <optgroup> dans le <select name="location">.
            'countries'      => Country::casesGroupedFr(),
        ]);
    }

    /**
     * Annuaire public des artistes — liste tous les profils.
     * Permet de découvrir les artistes présents sur la plateforme.
     *
     * PAYWALL (ADR-0022, Lot D) : réservé aux abonnés et aux admins.
     * Les utilisateurs gratuits sont redirigés vers /tarifs avec un flash message.
     */
    #[Route('/directory', name: 'directory')]
    public function directory(): Response
    {
        // ── Vérification du paywall freemium : annuaire artistes réservé aux abonnés ──
        // Message au tu, comme la page /tarifs où il s'affiche
        // (tests/E2E/SubscriptionWordingTest.php).
        if (!$this->isGranted(FreemiumVoter::FEATURE_DIRECTORY)) {
            $this->addFlash(
                'info',
                'L\'annuaire des artistes est réservé aux abonnés Bazaart. Découvre nos offres ci-dessous.'
            );
            return $this->redirectToRoute('app_pricing');
        }

        // Charge les profils artistes triés alphabétiquement
        // (sans ceux des comptes anonymisés, écartés par le repository)
        $profiles = $this->profileRepository->findAllForDirectory();

        return $this->render('artist_profile/directory.html.twig', [
            'profiles' => $profiles,
        ]);
    }

    /**
     * Affiche le profil public d'un artiste par son ID.
     * Accessible à tous les membres connectés (pas seulement le propriétaire).
     *
     * Compte anonymisé (suppression RGPD) → 404, exactement comme un profil
     * qui n'existe pas : la règle est portée par findPubliclyVisible().
     */
    #[Route('/{id}', name: 'public', requirements: ['id' => '\d+'])]
    public function publicShow(int $id): Response
    {
        // On cherche le profil par son ID, seulement s'il est encore montrable
        $profile = $this->profileRepository->findPubliclyVisible($id);

        if ($profile === null) {
            throw $this->createNotFoundException('Profil artiste introuvable.');
        }

        // On réutilise le même template que le profil personnel.
        // Le template gère lui-même l'affichage du bouton "Modifier" selon le propriétaire.
        return $this->render('artist_profile/show.html.twig', [
            'profile' => $profile,
        ]);
    }

    /**
     * ADR-0046 (D6) : le profil artiste est réservé aux comptes qui ont droit au
     * matching ; une structure ou une demande de structure n'en crée pas.
     *
     * Renvoie vers le tableau de bord, qui affiche les messages flash.
     *
     * @return Response|null la redirection à renvoyer, ou null si le compte peut continuer
     */
    private function denyStructureAccounts(): ?Response
    {
        if ($this->isGranted(MatchingVoter::MATCHING_FORM)) {
            return null;
        }
        $this->addFlash('info', 'Ce compte est un compte structure : le profil artiste est réservé aux comptes artistes.');

        return $this->redirectToRoute('app_dashboard');
    }
}
