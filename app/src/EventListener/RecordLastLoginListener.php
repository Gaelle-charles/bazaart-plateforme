<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * RecordLastLoginListener — note la date de chaque connexion réussie.
 *
 * LoginSuccessEvent est envoyé par Symfony pour toutes les façons de se
 * connecter : formulaire, Google, « se souvenir de moi » (cookie de 7 jours,
 * qui reconnecte la personne quand sa session a expiré) et connexion
 * automatique après l'inscription. Une seule écoute suffit donc.
 *
 * Cette date sert à repérer les comptes inactifs depuis 3 ans (ADR-0042). Se
 * reconnecter annule aussi l'effacement annoncé par e-mail à un compte inactif.
 */
#[AsEventListener(event: LoginSuccessEvent::class)]
final class RecordLastLoginListener
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {}

    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();

        // Un compte supprimé ne peut pas se connecter (UserChecker) : garde-fou.
        if (!$user instanceof User || $user->isAnonymized()) {
            return;
        }

        $user->setLastLoginAt(new \DateTime())
            ->setInactivityWarningSentAt(null);

        $this->entityManager->flush();
    }
}
