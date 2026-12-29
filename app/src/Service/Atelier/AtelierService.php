<?php

declare(strict_types=1);

namespace App\Service\Atelier;

use App\DTO\Atelier\ApplicationFormData;
use App\Entity\OpportunityApplication;
use App\Entity\Resource;
use App\Entity\User;
use App\Enum\ApplicationStage;
use App\Repository\OpportunityApplicationRepository;
use App\Service\Project\ProjectClock;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Règles métier de « Mon atelier » : tout ce qui MODIFIE les candidatures
 * (ADR-0040, lot 1).
 *
 * Les contrôleurs restent fins (convention CLAUDE.md) : ils vérifient le jeton
 * CSRF et les droits (AtelierVoter), valident le DTO, puis appellent une méthode
 * d'ici. Les lectures (vue d'ensemble, Kanban, tuile du tableau de bord) sont dans
 * AtelierOverview.
 *
 * Chaque méthode publique fait son propre flush() : une action de l'artiste =
 * une écriture en base, ce qui garde les contrôleurs simples.
 *
 * Ordre des cartes : dans chaque étape, la position 0 est en haut. Une carte qui
 * arrive dans une étape (ajout, changement d'étape) passe en tête et les autres
 * descendent d'un cran : c'est la carte sur laquelle l'artiste vient d'agir,
 * c'est donc celle qu'il cherche des yeux.
 */
final class AtelierService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OpportunityApplicationRepository $applications,
        // ProjectClock vient de l'Espace projets mais n'a rien de spécifique : il
        // donne « maintenant » et « aujourd'hui » dans le fuseau du projet
        // (PROJECT_TIMEZONE). On le réutilise plutôt que d'en écrire un second.
        private readonly ProjectClock $clock,
    ) {}

    /**
     * Ajoute une opportunité du catalogue à l'atelier (cœur ou swipe droite).
     *
     * Idempotent : si l'artiste l'a déjà retenue, on renvoie la candidature
     * existante sans rien changer (un double clic ou un second swipe ne crée
     * pas de doublon et ne remet pas l'étape à zéro).
     *
     * Deux requêtes SIMULTANÉES (cœur et swipe en même temps, deux onglets)
     * passeraient toutes deux le test « existe déjà ? », et la seconde heurterait
     * la contrainte d'unicité (erreur 500). On verrouille donc la ligne de
     * l'artiste (SELECT … FOR UPDATE) le temps de la transaction : la seconde
     * requête attend la fin de la première, puis trouve la candidature créée.
     * Le verrou ne gêne personne d'autre : il ne porte que sur cet artiste.
     *
     * Le contrôleur a déjà vérifié que la ressource est publiée.
     *
     * @return array{application: OpportunityApplication, created: bool}
     */
    public function addFromCatalogue(User $user, Resource $resource): array
    {
        return $this->em->wrapInTransaction(function () use ($user, $resource): array {
            $this->em->lock($user, LockMode::PESSIMISTIC_WRITE);

            $existing = $this->applications->findOneByUserAndResource($user, $resource);
            if ($existing !== null) {
                return ['application' => $existing, 'created' => false];
            }

            $application = new OpportunityApplication($user);
            $application->setResource($resource);

            $this->placeFirst($application);
            $this->em->persist($application);
            $this->em->flush();

            return ['application' => $application, 'created' => true];
        });
    }

    /**
     * Crée une candidature extérieure à partir du formulaire (DTO déjà validé).
     */
    public function createExternal(User $user, ApplicationFormData $data): OpportunityApplication
    {
        $application = new OpportunityApplication($user);
        $application
            ->setExternalTitle($data->title)
            ->setExternalOrganization($data->organization)
            ->setExternalUrl($data->url)
            ->setPersonalDeadline($data->personalDeadline);

        // L'artiste peut enregistrer une candidature déjà en cours ou déjà
        // déposée : l'étape choisie dans le formulaire est respectée.
        $application->changeStage($data->stage, $this->clock->now());

        $this->placeFirst($application);
        $this->em->persist($application);
        $this->em->flush();

        return $application;
    }

    /**
     * Enregistre la fiche de travail : étape, date limite personnelle et, pour une
     * candidature extérieure seulement, titre, organisme et lien. (Une opportunité
     * du catalogue garde les informations de sa fiche, tenues à jour par l'équipe.)
     */
    public function updateDetails(OpportunityApplication $application, ApplicationFormData $data): void
    {
        if ($application->isExternal()) {
            $application
                ->setExternalTitle($data->title)
                ->setExternalOrganization($data->organization)
                ->setExternalUrl($data->url);
        }

        $application->setPersonalDeadline($data->personalDeadline);

        if ($data->stage !== $application->getStage()) {
            $application->changeStage($data->stage, $this->clock->now());
            $this->placeFirst($application);
        }

        $this->em->flush();
    }

    /**
     * Change l'étape depuis la liste mobile (menu déroulant) : la carte passe en
     * tête de sa nouvelle étape.
     */
    public function changeStage(OpportunityApplication $application, ApplicationStage $stage): void
    {
        if ($stage === $application->getStage()) {
            return;
        }

        $application->changeStage($stage, $this->clock->now());
        $this->placeFirst($application);
        $this->em->flush();
    }

    /**
     * Glisser-déposer du Kanban : la carte arrive dans $stage et la colonne prend
     * l'ordre envoyé par le navigateur.
     *
     * $orderedIds est l'ordre des cartes de la colonne d'arrivée APRÈS le dépôt,
     * tel que le navigateur l'affiche. On ne lui fait pas confiance pour autant :
     *   - les identifiants qui ne sont pas des candidatures de CET artiste dans
     *     cette étape sont ignorés (on ne réordonne jamais les cartes d'un autre) ;
     *   - les cartes de la colonne absentes de la liste (onglet resté ouvert
     *     pendant un ajout ailleurs, par exemple) sont rangées à la suite.
     *
     * @param list<int> $orderedIds
     */
    public function moveOnBoard(OpportunityApplication $application, ApplicationStage $stage, array $orderedIds): void
    {
        $application->changeStage($stage, $this->clock->now());

        // La requête lit l'état en BASE : si l'étape vient de changer, la carte
        // déplacée n'y figure pas encore, on l'ajoute donc à la main.
        $cards = [];
        foreach ($this->applications->findInColumn($application->getUser(), [$stage]) as $card) {
            $cards[(int) $card->getId()] = $card;
        }
        $cards[(int) $application->getId()] = $application;

        $position = 0;
        $placed   = [];
        foreach ($orderedIds as $id) {
            if (isset($cards[$id]) && !isset($placed[$id])) {
                $cards[$id]->setPosition($position++);
                $placed[$id] = true;
            }
        }
        foreach ($cards as $id => $card) {
            if (!isset($placed[$id])) {
                $card->setPosition($position++);
            }
        }

        $this->em->flush();
    }

    /**
     * Enregistre les notes (appelé à chaque pause de frappe par atelier.js).
     * Une note vide ou faite d'espaces est enregistrée comme « pas de note ».
     */
    public function saveNotes(OpportunityApplication $application, string $notes): void
    {
        $application->setNotes(trim($notes) === '' ? null : $notes);
        $this->em->flush();
    }

    /**
     * Retire une candidature de l'atelier (cœur retiré, ou bouton « Supprimer »).
     *
     * La confirmation, quand la candidature contient du travail, est demandée
     * AVANT d'arriver ici (contrôleur et JavaScript) : cette méthode supprime.
     */
    public function remove(OpportunityApplication $application): void
    {
        $this->em->remove($application);
        $this->em->flush();
    }

    /** La visite guidée a été vue (terminée ou passée) : elle ne s'affiche plus. */
    public function markTourSeen(User $user): void
    {
        if ($user->getAtelierTourSeenAt() === null) {
            $user->setAtelierTourSeenAt($this->clock->now());
            $this->em->flush();
        }
    }

    /** L'artiste masque la checklist « Bien démarrer » de la vue d'ensemble. */
    public function hideChecklist(User $user): void
    {
        if ($user->getAtelierChecklistHiddenAt() === null) {
            $user->setAtelierChecklistHiddenAt($this->clock->now());
            $this->em->flush();
        }
    }

    /**
     * Met la candidature en tête de son étape : position 0, et les autres cartes
     * de l'étape sont renumérotées 1, 2, 3… dans leur ordre actuel.
     *
     * On renumérote plutôt que de donner une position négative : les positions
     * restent lisibles en base et ne dérivent pas au fil des mois.
     */
    private function placeFirst(OpportunityApplication $application): void
    {
        $application->setPosition(0);

        $position = 1;
        foreach ($this->applications->findInColumn($application->getUser(), [$application->getStage()]) as $card) {
            if ($card === $application) {
                continue;
            }
            $card->setPosition($position++);
        }
    }
}
