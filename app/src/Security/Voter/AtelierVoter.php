<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\OpportunityApplication;
use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Droits d'accès à « Mon atelier » (ADR-0040).
 *
 * Deux questions :
 *   - ACCESS : la personne connectée peut-elle ouvrir l'atelier ? Oui pour les
 *     artistes (ROLE_ARTIST, et donc les admins par la hiérarchie des rôles).
 *   - EDIT   : peut-elle lire et modifier CETTE candidature ? Seulement si elle
 *     en est l'autrice. Même un admin ne lit pas les notes d'un artiste : ce sont
 *     des données personnelles (brouillons, budgets, refus).
 *
 * Convention du projet (CLAUDE.md) : on passe par Security::isGranted() et jamais
 * par $user->getRoles(), qui ignorerait la hiérarchie définie dans security.yaml.
 *
 * Dans le contrôleur : #[IsGranted(AtelierVoter::ACCESS)] sur la classe, puis
 * $this->denyAccessUnlessGranted(AtelierVoter::EDIT, $application) sur chaque
 * action qui reçoit une candidature. Une candidature d'un autre artiste répond
 * 403 : son existence n'est pas un secret (identifiant numérique), son contenu si.
 *
 * @extends Voter<string, mixed>
 */
final class AtelierVoter extends Voter
{
    public const string ACCESS = 'ATELIER_ACCESS';
    public const string EDIT   = 'ATELIER_APPLICATION_EDIT';

    public function __construct(
        private readonly Security $security,
    ) {}

    protected function supports(string $attribute, mixed $subject): bool
    {
        return match ($attribute) {
            self::ACCESS => true,
            self::EDIT   => $subject instanceof OpportunityApplication,
            default      => false,
        };
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        if (!$this->security->isGranted('ROLE_ARTIST')) {
            return false;
        }

        return match ($attribute) {
            self::ACCESS => true,
            // Comparaison par identifiant : deux objets User peuvent représenter
            // la même personne (proxy Doctrine contre entité chargée).
            self::EDIT   => $subject instanceof OpportunityApplication
                && $subject->getUser()->getId() === $user->getId(),
            default      => false,
        };
    }
}
