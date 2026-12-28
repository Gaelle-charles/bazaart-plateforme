<?php

declare(strict_types=1);

namespace App\Controller;

use App\DTO\Structure\StructureApplicationData;
use App\Entity\User;
use App\Enum\StructureType;
use App\Security\Voter\StructureVoter;
use App\Service\OrganizationProfileService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Profil de la structure : consultation et modification.
 *
 * ADR-0046 : ces pages sont celles d'une structure VALIDÉE
 * (StructureVoter::STRUCTURE_VIEW_DASHBOARD : ROLE_STRUCTURE accordé et profil
 * partenaire). Avant la validation, le profil se complète et se corrige dans la
 * demande (/structure/register), qui gère l'état de la demande : sinon, une demande
 * en cours d'examen pourrait être modifiée pendant que l'équipe la lit. Un admin sans
 * profil partenaire est aussi renvoyé vers la demande : il n'a pas de profil à modifier.
 */
#[IsGranted('ROLE_USER')]
#[Route('/profile/organization', name: 'app_org_profile_')]
class OrganizationProfileController extends AbstractController
{
    public function __construct(
        private readonly OrganizationProfileService $profileService,
    ) {}

    /**
     * Affiche le profil de la structure validée de l'utilisateur connecté.
     *
     * Variable du gabarit : profile (OrganizationProfile, jamais nul : la garde exige
     * un profil partenaire).
     */
    #[Route('', name: 'show')]
    public function show(): Response
    {
        // ADR-0046 : réservé aux structures validées (voir le docblock de la classe).
        $denied = $this->denyUnvalidatedStructures();
        if ($denied !== null) {
            return $denied;
        }

        /** @var User $user */
        $user = $this->getUser();

        // Le cas « pas de profil » ne peut plus se produire : la garde exige un profil
        // partenaire (StructureVoter lit ce même $user->getOrganizationProfile()).
        return $this->render('organization_profile/show.html.twig', [
            'profile' => $user->getOrganizationProfile(),
        ]);
    }

    /**
     * Formulaire de modification du profil de la structure validée.
     *
     * Depuis ADR-0046, cette page ne crée plus de profil : il naît avec la demande de
     * compte structure (/structure/register, StructureService::applyAsStructure()).
     * OrganizationProfileService::saveProfile() exige donc un profil existant.
     *
     * GET  → formulaire prérempli depuis le profil (StructureApplicationData::fromProfile()).
     * POST → CSRF, lecture et validation (StructureApplicationData), contrôle du logo
     *        et enregistrement par le service. En cas d'erreur, le formulaire est
     *        réaffiché avec le code 422, les messages et les saisies.
     *
     * Variables du gabarit organization_profile/edit.html.twig (Twig est en
     * strict_variables en test : toutes sont TOUJOURS passées) :
     *   - profile        : OrganizationProfile, jamais nul (la garde exige un profil partenaire) ;
     *   - form           : StructureApplicationData, valeurs des champs ;
     *   - errors         : list<string>, messages d'erreur (vide en GET) ;
     *   - structureTypes : list<StructureType>, options de la liste « Type de structure ».
     */
    #[Route('/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Request $request): Response
    {
        // ADR-0046 : réservé aux structures validées, AVANT le CSRF : une demande en
        // cours d'examen ne se modifie pas ici.
        $denied = $this->denyUnvalidatedStructures();
        if ($denied !== null) {
            return $denied;
        }

        /** @var User $user */
        $user = $this->getUser();
        // Jamais nul ici : la garde exige un profil partenaire.
        $profile = $user->getOrganizationProfile();

        if ($request->isMethod('POST')) {
            // ── Validation CSRF ──────────────────────────────────────────────
            // On vérifie en priorité absolue que le token soumis correspond
            // au token généré pour cet utilisateur et cette action.
            // isCsrfTokenValid() compare le token reçu avec celui stocké en session ;
            // si quelqu'un soumet ce formulaire depuis un autre site, le token sera absent
            // ou invalide → on rejette la requête avant tout traitement de données.
            if (!$this->isCsrfTokenValid('org_profile_edit', $request->request->get('_token'))) {
                $this->addFlash('error', 'Token de sécurité invalide. Veuillez réessayer.');
                return $this->redirectToRoute('app_org_profile_edit');
            }

            // ── Lecture et validation de la saisie (ADR-0046) ────────────────
            // Même DTO et même validation que la demande de compte structure.
            // validate(false) : pas de case de conversion, le profil appartient
            // déjà à une structure.
            $form   = StructureApplicationData::fromRequest($request);
            $errors = $form->validate(false);

            if ($errors === []) {
                // Un champ « logo » envoyé sous une autre forme (tableau) est ignoré.
                $logoFile = $request->files->get('logo');

                // Contrôle du logo (type lu dans le contenu, 5 Mo au plus), puis
                // enregistrement. Renvoie la liste des erreurs, vide si tout est fait.
                $errors = $this->profileService->saveProfile(
                    $user,
                    $form,
                    $logoFile instanceof UploadedFile ? $logoFile : null,
                );
            }

            if ($errors !== []) {
                // Erreur de validation ou logo refusé : on réaffiche le formulaire
                // (code 422) avec les messages et les saisies, pour que l'utilisateur
                // n'ait pas tout à retaper.
                return $this->render('organization_profile/edit.html.twig', [
                    'profile'        => $profile,
                    'form'           => $form,
                    'errors'         => $errors,
                    'structureTypes' => StructureType::cases(),
                ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            $this->addFlash('success', 'Profil de la structure mis à jour.');
            return $this->redirectToRoute('app_org_profile_show');
        }

        // GET : formulaire prérempli depuis le profil enregistré.
        return $this->render('organization_profile/edit.html.twig', [
            'profile'        => $profile,
            'form'           => StructureApplicationData::fromProfile($profile),
            'errors'         => [],
            'structureTypes' => StructureType::cases(),
        ]);
    }

    /**
     * ADR-0046 : avant la validation, le profil se corrige dans la demande
     * (/structure/register), qui gère l'état de la demande. Ces pages sont celles
     * d'une structure validée (StructureVoter::STRUCTURE_VIEW_DASHBOARD, la règle de
     * /structure/dashboard : ROLE_STRUCTURE accordé et profil partenaire).
     *
     * @return Response|null la redirection à renvoyer, ou null si le compte peut continuer
     */
    private function denyUnvalidatedStructures(): ?Response
    {
        if ($this->isGranted(StructureVoter::STRUCTURE_VIEW_DASHBOARD)) {
            return null;
        }
        $this->addFlash('info', 'Le profil de votre structure se complète et se corrige depuis votre demande de compte structure.');

        return $this->redirectToRoute('app_structure_register');
    }
}
