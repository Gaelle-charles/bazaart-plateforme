<?php

declare(strict_types=1);

namespace App\Service;

use App\DTO\Structure\StructureApplicationData;
use App\Entity\OrganizationProfile;
use App\Entity\User;
use App\Repository\OrganizationProfileRepository;
use App\Repository\ResourceAlertRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * StructureService : logique métier des demandes de compte structure (ADR-0044).
 *
 * Quatre transitions, une méthode chacune :
 *   1. applyAsStructure()           → la structure envoie (ou renvoie après refus) sa demande ;
 *   2. activateStructure()          → l'équipe valide : règle « Structure seulement »
 *                                     (ROLE_STRUCTURE ajouté, ROLE_ARTIST retiré) ;
 *   3. rejectStructureApplication() → l'équipe refuse : la demande peut être corrigée et renvoyée ;
 *   4. revertToArtist()             → « Je suis finalement artiste » : le compte devient artiste.
 *
 * Et le rôle admin (bouton « Admin » de la page Utilisateurs, AdminController::toggleAdmin()) :
 *   5. promoteAdmin() et demoteAdmin() → un admin est exempté de la règle « Structure
 *                                        seulement » ; elle s'applique quand il perd ROLE_ADMIN.
 *
 * Règles communes (ADR-0044) :
 *   - chaque transition fait UN SEUL flush(), donc une seule transaction SQL ;
 *   - les emails de décision partent APRÈS le flush() (StructureNotifier). Un échec
 *     d'envoi n'annule pas la décision : il est journalisé, et l'admin le voit dans son
 *     message flash grâce à StructureDecisionResult ;
 *   - tout calcul qui MODIFIE des rôles part des rôles stockés (User::getStoredRoles()),
 *     jamais de getRoles() ni de isGranted() : un admin hérite de ROLE_ARTIST par la
 *     hiérarchie, mais ne l'a pas forcément en base ;
 *   - la validation de la saisie n'est pas ici : StructureApplicationData::validate(),
 *     appelée par le contrôleur avant le service. Les gardes d'état (demande déjà
 *     traitée, déjà en attente…) restent dans le service, parce qu'un POST direct peut
 *     contourner l'écran.
 *
 * PRINCIPE : aucune logique métier dans les contrôleurs. Ils appellent ces méthodes,
 * puis posent un message flash et redirigent.
 */
class StructureService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly OrganizationProfileRepository $orgRepository,
        // Emails de validation et de refus, envoyés après le flush.
        private readonly StructureNotifier $notifier,
        // Coupure de l'alerte email de ressources quand ROLE_ARTIST est retiré (D4).
        private readonly ResourceAlertRepository $alertRepository,
    ) {}

    // ─────────────────────────────────────────────────────────────────────────
    // 1. DEMANDE (PREMIER ENVOI OU RENVOI APRÈS REFUS)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Enregistre la demande de compte structure (première demande ou renvoi après refus).
     *
     * Ne touche PAS aux rôles : un artiste qui candidate reste artiste jusqu'à la
     * validation (ADR-0044, D3). La date de demande est remise à maintenant à chaque
     * envoi : une demande renvoyée après refus repasse en fin de file d'attente.
     *
     * À appeler avec des données déjà validées (StructureApplicationData::validate()
     * sans erreur) : le service n'en refait pas la validation.
     *
     * @return OrganizationProfile|string le profil enregistré, ou un message d'erreur
     */
    public function applyAsStructure(User $user, StructureApplicationData $data): OrganizationProfile|string
    {
        // Le profil est normalement chargé avec le compte (relation inverse OneToOne,
        // toujours hydratée par Doctrine). Le repository sert de filet si le compte a
        // été chargé sans lui.
        $profile = $user->getOrganizationProfile() ?? $this->orgRepository->findByUser($user);

        // ── Gardes d'état ─────────────────────────────────────────────────────
        // Le contrôleur ne montre pas le formulaire dans ces deux cas, mais un POST
        // direct reste possible : on refuse ici, sans rien modifier.
        $status = $profile?->getStructureApplicationStatus();
        if ($status === 'approved') {
            return 'Votre compte est déjà une structure validée.';
        }
        if ($status === 'pending') {
            return 'Votre demande est déjà en cours d\'examen.';
        }

        if ($profile === null) {
            $profile = new OrganizationProfile();
            // Ordre imposé : setUser() AVANT User::setOrganizationProfile(), qui lit
            // $profile->getUser() (propriété typée non initialisée sinon : Error PHP).
            $profile->setUser($user);
            $user->setOrganizationProfile($profile);
        } elseif ($user->getOrganizationProfile() === null) {
            // Profil retrouvé par le repository : on pose aussi le côté compte de la
            // relation, pour que User::getStructureRequestStatus() le voie dès cette requête.
            $user->setOrganizationProfile($profile);
        }

        // ── Champs saisis ─────────────────────────────────────────────────────
        // applyTo() recopie les 7 champs du formulaire (nom, type, email de contact,
        // SIRET, description, site, localisation), exactement comme la modification
        // du profil par une structure validée (OrganizationProfileService::saveProfile()).
        // setSiret() retire déjà les espaces et les tirets.
        $data->applyTo($profile);

        // ── Dates de la demande ───────────────────────────────────────────────
        // Nouvelle date à chaque envoi, et plus de refus en cours : la demande est
        // « en attente » (OrganizationProfile::getStructureApplicationStatus()).
        $profile->setStructureApplicationAt(new \DateTime());
        $profile->setStructureRejectedAt(null);

        // persist() explicite pour un profil tout neuf (sans effet sur un profil déjà
        // enregistré). Un seul flush : INSERT ou UPDATE dans une transaction.
        $this->em->persist($profile);
        $this->em->flush();

        return $profile;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 2. VALIDATION PAR L'ÉQUIPE (D4)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Valide la demande (ADR-0044, D4, règle « Structure seulement ») :
     *   - ajoute ROLE_STRUCTURE et RETIRE ROLE_ARTIST (rôles stockés), sauf pour un
     *     admin (règle unique, comme la migration D10(b)) : un compte qui a ROLE_ADMIN
     *     stocké garde ROLE_ARTIST tant qu'il est admin. demoteAdmin() retire
     *     ROLE_ARTIST, et coupe l'alerte, quand il perd ROLE_ADMIN ;
     *   - garde ROLE_ADMIN, ROLE_MODERATOR et ROLE_PROJECT ;
     *   - coupe l'alerte email de ressources si ROLE_ARTIST est retiré (les alertes
     *     servent le matching artiste) ;
     *   - efface le choix fait à l'inscription (User::$structureRequestedAt) ;
     *   - envoie l'email de validation à l'adresse de connexion, après le flush.
     *
     * Les lignes de « Mon atelier » (opportunity_applications) restent en base,
     * inaccessibles : AtelierVoter exige ROLE_ARTIST. Un abonnement en cours n'est pas
     * résilié (l'avertissement du formulaire le dit, D7).
     *
     * Effet de bord connu : si la personne est connectée, Symfony la déconnecte à sa
     * prochaine requête (rôles modifiés). L'email le dit.
     *
     * @param User $admin l'admin connecté qui valide (enregistré comme validateur)
     */
    public function activateStructure(OrganizationProfile $orgProfile, User $admin): StructureDecisionResult
    {
        $user = $orgProfile->getUser();

        // ── Gardes : rien n'est modifié, aucun email ne part ─────────────────
        if ($user->isAnonymized()) {
            return StructureDecisionResult::refused('Ce compte a été supprimé : la demande ne peut plus être traitée.');
        }
        // Seule une demande en attente se valide : pas une demande refusée (elle doit
        // d'abord être renvoyée), ni une structure déjà validée (double clic, deux admins).
        if ($orgProfile->getStructureApplicationStatus() !== 'pending') {
            return StructureDecisionResult::refused('Cette demande a déjà été traitée.');
        }

        // ── Rôles : calcul sur les rôles STOCKÉS ──────────────────────────────
        $storedRoles = $user->getStoredRoles();
        $isAdmin = in_array('ROLE_ADMIN', $storedRoles, true);
        // Vrai si CETTE validation retire ROLE_ARTIST : jamais pour un admin.
        $wasArtist = in_array('ROLE_ARTIST', $storedRoles, true) && !$isAdmin;

        // ROLE_ADMIN, ROLE_MODERATOR et ROLE_PROJECT passent tels quels : seul
        // ROLE_ARTIST est retiré, et seulement hors admin.
        $roles = $wasArtist
            ? array_filter($storedRoles, static fn (string $role): bool => $role !== 'ROLE_ARTIST')
            : $storedRoles;
        $roles[] = 'ROLE_STRUCTURE';
        $user->setRoles($roles);            // setRoles() remet toujours une liste JSON, sans doublon

        // Le choix « Structure » de l'inscription a abouti : plus de redirection forcée
        // vers /structure/register.
        $user->setStructureRequestedAt(null);

        // ── Alerte email de ressources ────────────────────────────────────────
        // Alerte : créée depuis le matching artiste (SwipeController::createAlert,
        // MATCHING_VIEW), et sa page de réglage est réservée aux abonnés après l'essai
        // gratuit (FreemiumVoter::FEATURE_ALERTS). Une structure sans abonnement ne
        // pourrait plus l'arrêter : on la coupe. Rien n'est supprimé, les filtres restent
        // en base. Choix par défaut, question ouverte d'ADR-0044.
        // Un admin garde ROLE_ARTIST : son alerte n'est pas touchée (findByUser() n'est
        // même pas appelé).
        $alertDisabled = false;
        if ($wasArtist) {
            $alert = $this->alertRepository->findByUser($user);
            if ($alert !== null && $alert->isNotifyOnNewResource()) {
                $alert->setNotifyOnNewResource(false);
                $alertDisabled = true;
            }
        }

        // ── Profil : structure validée ────────────────────────────────────────
        $orgProfile->setIsStructurePartner(true);
        $orgProfile->setStructureActivatedAt(new \DateTime());
        $orgProfile->setStructureActivationValidatedBy($admin);
        $orgProfile->setStructureRejectedAt(null);
        // structureApplicationAt est conservé : historique de la demande.

        // Compte, profil et alerte sont des entités déjà gérées par Doctrine (chargées
        // depuis la base) : pas de persist() à faire. Une seule transaction.
        $this->em->flush();

        // Après le flush : un échec d'envoi ne défait pas la validation.
        $emailSent = $this->notifier->sendApproved($orgProfile, $wasArtist, $alertDisabled);

        return StructureDecisionResult::done($emailSent, $wasArtist);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 3. REFUS PAR L'ÉQUIPE (D5)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Refuse la demande (ADR-0044, D5). La date de demande est CONSERVÉE et la date de
     * refus enregistrée : la structure voit l'écran « Demande refusée » et peut corriger
     * puis renvoyer. Les rôles ne changent pas. Email de refus après le flush.
     *
     * Différence avec l'ancien code : il effaçait structureApplicationAt (la demande
     * disparaissait sans trace) et remettait isStructurePartner à false, ce qui pouvait
     * laisser ROLE_STRUCTURE sans structure validée. Ici, seule une demande en attente
     * peut être refusée.
     */
    public function rejectStructureApplication(OrganizationProfile $orgProfile): StructureDecisionResult
    {
        $user = $orgProfile->getUser();

        // ── Gardes : rien n'est modifié, aucun email ne part ─────────────────
        if ($user->isAnonymized()) {
            return StructureDecisionResult::refused('Ce compte a été supprimé : la demande ne peut plus être traitée.');
        }
        if ($orgProfile->getStructureApplicationStatus() !== 'pending') {
            return StructureDecisionResult::refused('Cette demande a déjà été traitée.');
        }

        $orgProfile->setStructureRejectedAt(new \DateTimeImmutable());
        $this->em->flush();

        // ── Contenu de l'email ────────────────────────────────────────────────
        $storedRoles = $user->getStoredRoles();
        $wasArtist = in_array('ROLE_ARTIST', $storedRoles, true);
        // « Je suis finalement artiste » n'est proposé qu'à un compte qui n'est ni
        // artiste, ni structure, ni admin (même règle que StructureVoter::STRUCTURE_BECOME_ARTIST).
        $canBecomeArtist = !$wasArtist
            && !in_array('ROLE_STRUCTURE', $storedRoles, true)
            && !in_array('ROLE_ADMIN', $storedRoles, true);

        // Après le flush : un échec d'envoi ne défait pas le refus.
        $emailSent = $this->notifier->sendRejected($orgProfile, $canBecomeArtist);

        return StructureDecisionResult::done($emailSent, $wasArtist);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 4. RETOUR AU COMPTE ARTISTE (D5, « JE SUIS FINALEMENT ARTISTE »)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * « Je suis finalement artiste » (ADR-0044, D5) : pour un compte « Structure »
     * (valeur technique 'organisation') qui n'a pas encore envoyé sa demande, ou dont
     * la demande a été refusée. Donne ROLE_ARTIST, efface le choix d'inscription et
     * abandonne la demande. Le profil organisation non validé est gardé (rien n'est supprimé).
     *
     * Refusé pendant l'examen d'une demande ('pending'), et pour un compte déjà
     * artiste, structure ou admin : même règle que StructureVoter::STRUCTURE_BECOME_ARTIST,
     * qui protège déjà la route. Ce contrôle est une défense en profondeur.
     *
     * Le service ne reconnecte pas la personne : c'est le rôle du contrôleur, parce que
     * Security::login() dépend de la requête. Sans cela, Symfony la déconnecterait à la
     * requête suivante (rôles modifiés).
     *
     * @return string|null null si c'est fait, sinon un message d'erreur
     */
    public function revertToArtist(User $user): ?string
    {
        $storedRoles = $user->getStoredRoles();
        if (
            !in_array($user->getStructureRequestStatus(), ['to_send', 'rejected'], true)
            || in_array('ROLE_ARTIST', $storedRoles, true)
            || in_array('ROLE_STRUCTURE', $storedRoles, true)
            || in_array('ROLE_ADMIN', $storedRoles, true)
        ) {
            return 'Ce compte ne peut pas être passé en compte artiste depuis cette page.';
        }

        // Calcul sur les rôles stockés : ROLE_MODERATOR ou ROLE_PROJECT éventuels sont gardés.
        $storedRoles[] = 'ROLE_ARTIST';
        $user->setRoles($storedRoles);
        $user->setStructureRequestedAt(null);

        // La demande est abandonnée : plus de date de demande ni de refus. Le profil
        // lui-même (nom, description…) reste en base. Une structure validée ne passe
        // jamais ici (garde ci-dessus), le test isStructurePartner() est un filet.
        $profile = $user->getOrganizationProfile();
        if ($profile !== null && !$profile->isStructurePartner()) {
            $profile->setStructureApplicationAt(null);
            $profile->setStructureRejectedAt(null);
        }

        // Compte et profil déjà gérés par Doctrine : un seul flush, une transaction.
        $this->em->flush();

        return null;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 5. RÔLE ADMIN : PROMOTION ET RÉTROGRADATION (AdminController::toggleAdmin())
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Donne ROLE_ADMIN au compte (bouton « Admin » de la page Utilisateurs).
     *
     * Les autres rôles stockés sont gardés (ROLE_ARTIST, ROLE_STRUCTURE…) : un admin est
     * exempté de la règle « Structure seulement » tant qu'il est admin (ADR-0044, §1).
     * L'alerte email n'est pas touchée : un admin a le matching par la hiérarchie
     * (ROLE_ADMIN hérite de ROLE_ARTIST dans security.yaml). Un seul flush.
     */
    public function promoteAdmin(User $user): void
    {
        // Calcul sur les rôles STOCKÉS : getRoles() ajouterait ROLE_USER.
        $roles   = $user->getStoredRoles();
        $roles[] = 'ROLE_ADMIN';
        // setRoles() retire un doublon éventuel et enregistre toujours une liste JSON.
        $user->setRoles($roles);

        $this->em->flush();
    }

    /**
     * Retire ROLE_ADMIN au compte (bouton « Admin » de la page Utilisateurs).
     *
     * C'est à ce moment que la règle « Structure seulement » s'applique à un ancien
     * admin (ADR-0044, §1). Calcul sur les rôles STOCKÉS :
     *   - structure validée (ROLE_STRUCTURE stocké) : ROLE_ARTIST est retiré, comme à
     *     la validation ; un admin le gardait tant qu'il était admin ;
     *   - sinon, un ancien admin redevient artiste (ADR-0029 : jamais « membre seul »),
     *     SAUF s'il a une demande de compte structure (choix « Structure » à
     *     l'inscription, demande envoyée ou refusée) ou si son compte a été supprimé
     *     (anonymisé) ;
     *   - ROLE_MODERATOR et ROLE_PROJECT sont gardés.
     *
     * Alerte email des nouvelles opportunités : coupée quand le compte n'a plus
     * ROLE_ARTIST stocké après la rétrogradation. Jusque-là il avait le matching par la
     * hiérarchie de ROLE_ADMIN, et il le perd. Même règle et même raison qu'à la
     * validation (activateStructure(), ADR-0044 D4) : l'alerte sert le matching
     * artiste, et sa page de réglage est réservée aux abonnés après l'essai gratuit ;
     * sans abonnement, le compte ne pourrait plus l'arrêter. Rien n'est supprimé, les
     * filtres restent en base. Pour un admin qui a une demande de compte structure,
     * c'est aussi le seul moment où l'alerte peut être coupée : activateStructure() ne
     * la coupe que quand elle retire un ROLE_ARTIST stocké.
     *
     * Un seul flush. Si la personne est connectée, Symfony la déconnecte à sa prochaine
     * requête (rôles modifiés), comme pour toute modification de rôles.
     *
     * @return bool vrai si CETTE rétrogradation a coupé une alerte active (l'admin
     *              qui rétrograde en est prévenu)
     *
     * @throws \LogicException si le compte n'a pas ROLE_ADMIN stocké (erreur de
     *                         programmation : le contrôleur ne rétrograde qu'un admin)
     */
    public function demoteAdmin(User $user): bool
    {
        $storedRoles = $user->getStoredRoles();
        if (!in_array('ROLE_ADMIN', $storedRoles, true)) {
            throw new \LogicException('demoteAdmin() exige un compte qui a ROLE_ADMIN stocké.');
        }

        // ── Rôles : calcul sur les rôles STOCKÉS ──────────────────────────────
        $roles = array_filter($storedRoles, static fn (string $role): bool => $role !== 'ROLE_ADMIN');
        if (in_array('ROLE_STRUCTURE', $roles, true)) {
            // Il devient « structure seulement », comme toute structure validée.
            $roles = array_filter($roles, static fn (string $role): bool => $role !== 'ROLE_ARTIST');
        } elseif (
            !in_array('ROLE_ARTIST', $roles, true)
            && $user->getStructureRequestStatus() === null
            && !$user->isAnonymized()
        ) {
            // ADR-0029 : un ancien admin redevient artiste, sauf demande de compte
            // structure ou compte supprimé (ADR-0044).
            $roles[] = 'ROLE_ARTIST';
        }
        // setRoles() remet une liste JSON : array_filter() laisse des trous dans les clés.
        $user->setRoles($roles);

        // ── Alerte email : coupée si le compte perd le matching ───────────────
        // Un ancien admin qui garde ou retrouve ROLE_ARTIST garde son alerte :
        // findByUser() n'est même pas appelé.
        $alertDisabled = false;
        if (!in_array('ROLE_ARTIST', $user->getStoredRoles(), true)) {
            $alert = $this->alertRepository->findByUser($user);
            if ($alert !== null && $alert->isNotifyOnNewResource()) {
                $alert->setNotifyOnNewResource(false);
                $alertDisabled = true;
            }
        }

        // Compte et alerte sont déjà gérés par Doctrine : un seul flush, une transaction.
        $this->em->flush();

        return $alertDisabled;
    }
}
