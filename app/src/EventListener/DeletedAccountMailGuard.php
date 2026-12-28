<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * DeletedAccountMailGuard — aucun e-mail ne part vers un compte supprimé.
 *
 * À la suppression, l'e-mail du compte devient « anonymise_{id}@bazaart-deleted.fr »
 * (RgpdService::anonymizeUser()). Certains envois peuvent encore viser ce compte :
 * l'annulation d'une formation prévient tous les inscrits, par exemple, y compris
 * ceux qui ont supprimé leur compte depuis.
 *
 * Ce domaine n'existe pas : ces e-mails reviendraient en erreur, ce qui nuit à la
 * réputation d'envoi de Bazaart. Et si quelqu'un l'achetait un jour, il les
 * recevrait. Plutôt que de vérifier chaque envoi, on les arrête tous ici, au
 * moment où le Mailer s'apprête à envoyer :
 *   - tous les destinataires sont des comptes supprimés → l'e-mail n'est pas envoyé ;
 *   - seulement certains → l'e-mail part, mais pas vers eux.
 */
#[AsEventListener(event: MessageEvent::class)]
final class DeletedAccountMailGuard
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(MessageEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $recipients = $envelope->getRecipients();

        $kept = array_values(array_filter(
            $recipients,
            static fn (Address $address): bool => !self::isDeletedAccountAddress($address),
        ));

        if (count($kept) === count($recipients)) {
            return;
        }

        $message = $event->getMessage();
        $subject = $message instanceof Email ? $message->getSubject() : null;

        if ($kept === []) {
            // reject() arrête aussi la suite : l'e-mail n'est ni envoyé ni mis en file.
            $event->reject();
            $this->logger->info('E-mail non envoyé : son destinataire est un compte supprimé.', [
                'subject' => $subject,
            ]);

            return;
        }

        $envelope->setRecipients($kept);
        $this->logger->info('E-mail envoyé sans ses destinataires qui sont des comptes supprimés.', [
            'subject'  => $subject,
            'retirés' => count($recipients) - count($kept),
        ]);
    }

    private static function isDeletedAccountAddress(Address $address): bool
    {
        return str_ends_with(strtolower($address->getAddress()), '@' . User::DELETED_ACCOUNT_EMAIL_DOMAIN);
    }
}
