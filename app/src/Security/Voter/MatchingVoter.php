<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * MatchingVoter — Autorisations pour l'accès au moteur de matching (ADR-0021, Lot B).
 *
 * Ce voter centralise deux règles d'accès :
 *   - MATCHING_VIEW : consulter ses matchs. Seuls les artistes connectés (ROLE_ARTIST)
 *     y ont accès. Les admins aussi (par hiérarchie).
 *   - MATCHING_FORM : REMPLIR le formulaire de matching et l'onboarding, c'est-à-dire
 *     créer ou compléter un profil artiste (ADR-0046, D6). Ces écrans donnent
 *     ROLE_ARTIST : ils sont donc refusés aux structures validées et aux demandes de
 *     compte structure, qui ne doivent jamais devenir artistes par ce chemin.
 *
 * POURQUOI UN VOTER plutôt qu'un attribut #[IsGranted] dans le controller ?
 *   1. Lisibilité : la règle est dans un fichier dédié, pas disséminée dans les controllers.
 *   2. Évolutivité : si demain on ajoute une condition (ex: "artiste ET abonné"),
 *      on modifie ce voter sans toucher au controller.
 *   3. Testabilité : le voter peut être testé indépendamment du controller.
 *   4. Convention Bazaart (cf. CLAUDE.md §7) : toujours des Voters, jamais de checks
 *      inline de rôles (pas de $user->getRoles() ou in_array('ROLE_ARTIST')).
 *
 * UTILISATION dans le controller :
 *   $this->denyAccessUnlessGranted(MatchingVoter::MATCHING_VIEW);
 *   if (!$this->isGranted(MatchingVoter::MATCHING_FORM)) { ... redirection ... }
 *
 * Matrice (testée dans MatchingVoterTest) :
 *
 *   Compte                                                MATCHING_VIEW  MATCHING_FORM
 *   Admin                                                 oui            oui
 *   Artiste (avec ou sans demande de structure)           oui            oui
 *   Structure validée                                     non            non
 *   Demande de structure à envoyer, envoyée ou refusée    non            non
 *   Membre sans rôle ni demande (ancien compte, projets)  non            oui
 *   Visiteur                                              non            non
 *
 * @extends Voter<string, null>
 */
final class MatchingVoter extends Voter
{
    /**
     * Attribut pour consulter ses matchs.
     * Sujet = null (on ne vote pas sur une entité particulière, juste sur l'action).
     */
    public const string MATCHING_VIEW = 'MATCHING_VIEW';

    /**
     * Peut remplir le formulaire de matching et l'onboarding (créer son profil artiste).
     * Refusé aux structures validées et aux demandes de compte structure (ADR-0046, D6),
     * pour que ces écrans n'ajoutent jamais ROLE_ARTIST à ces comptes.
     * Sujet = null, comme MATCHING_VIEW.
     */
    public const string MATCHING_FORM = 'MATCHING_FORM';

    /**
     * Security est injecté pour utiliser isGranted() avec la role_hierarchy.
     * Rappel : isGranted('ROLE_ARTIST') respecte la hiérarchie définie dans security.yaml,
     * contrairement à in_array('ROLE_ARTIST', $user->getRoles()) qui ne la respecte pas.
     */
    public function __construct(private readonly Security $security) {}

    /**
     * Ce voter gère les attributs MATCHING_VIEW et MATCHING_FORM, sans sujet spécifique.
     * Le sujet est null : pas d'entité à vérifier, on vérifie juste le compte connecté.
     * Tout autre attribut : le voter s'abstient.
     *
     * @param string $attribute Attribut demandé
     * @param mixed  $subject   Toujours null pour ce voter
     */
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::MATCHING_VIEW || $attribute === self::MATCHING_FORM;
    }

    /**
     * MATCHING_VIEW : accordé si l'utilisateur est un artiste connecté (comportement
     * inchangé). Les admins héritent de tous les rôles via la hiérarchie → ont aussi accès.
     *
     * MATCHING_FORM : accordé à un artiste (ou un admin), et à un compte connecté qui
     * n'est ni structure ni en cours de demande de compte structure (ADR-0046, D6).
     *
     * @param string         $attribute MATCHING_VIEW ou MATCHING_FORM
     * @param null           $subject   Non utilisé
     * @param TokenInterface $token     Token de sécurité Symfony
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        // L'utilisateur doit être connecté (instance de notre classe User)
        $user = $token->getUser();
        if (!$user instanceof User) {
            // Non connecté → accès refusé
            return false;
        }

        // Artiste (même avec une demande de compte structure en cours : il reste artiste
        // jusqu'à la validation, ADR-0046 D3) ou admin (hiérarchie) : les deux attributs.
        if ($this->security->isGranted('ROLE_ARTIST')) {
            return true;
        }

        // Seuls les artistes (ROLE_ARTIST) peuvent consulter leurs matchs.
        if ($attribute === self::MATCHING_VIEW) {
            return false;
        }

        // MATCHING_FORM pour un compte non artiste : oui, sauf structure (rôle accordé)
        // ou demande de compte structure (à envoyer, envoyée ou refusée).
        // Reste autorisé : un membre sans rôle et sans demande (compte ancien ou
        // rétrogradé, ou compte de l'équipe projets) ; le formulaire lui donne
        // ROLE_ARTIST, comme avant (ADR-0026 et ADR-0029).
        return !$this->security->isGranted('ROLE_STRUCTURE') && $user->getStructureRequestStatus() === null;
    }
}
