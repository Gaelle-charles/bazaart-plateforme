<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * DeletedAccountMailGuardTest — aucun e-mail ne part vers un compte supprimé.
 *
 * L'e-mail d'un compte supprimé devient « anonymise_{id}@bazaart-deleted.fr ».
 * On passe par le vrai Mailer de l'application : c'est là que le garde-fou
 * (DeletedAccountMailGuard) arrête l'envoi, quel que soit le service qui l'a
 * demandé.
 *
 * SCÉNARIOS :
 *   1. Destinataire = compte supprimé → rien n'est envoyé
 *   2. Destinataire ordinaire → l'e-mail part (non-régression)
 *   3. Plusieurs destinataires dont un compte supprimé → l'e-mail part, sans lui
 */
final class DeletedAccountMailGuardTest extends AbstractE2ETestCase
{
    public function testCompteSupprime_RienNestEnvoye(): void
    {
        $this->send($this->email()->to('anonymise_42@bazaart-deleted.fr'));

        $this->assertEmailCount(0);
    }

    public function testDestinataireOrdinaire_LEmailPart(): void
    {
        $this->send($this->email()->to('kemi.adeola@test.fr'));

        $this->assertEmailCount(1);
    }

    public function testDestinatairesMelanges_LEmailPartSansLeCompteSupprime(): void
    {
        $this->send(
            $this->email()
                ->to('kemi.adeola@test.fr')
                ->bcc('anonymise_42@bazaart-deleted.fr', 'awa.diallo@test.fr')
        );

        $this->assertEmailCount(1);
        $recipients = array_map(
            static fn (Address $address): string => $address->getAddress(),
            self::getMailerEvents()[0]->getEnvelope()->getRecipients(),
        );
        $this->assertSame(['kemi.adeola@test.fr', 'awa.diallo@test.fr'], $recipients);
    }

    private function email(): Email
    {
        return (new Email())
            ->from('noreply@bazaart.fr')
            ->subject('Le live « Financer son premier album » est annulé')
            ->text('Bonjour, le live n\'aura pas lieu.');
    }

    private function send(Email $email): void
    {
        $mailer = static::getContainer()->get(MailerInterface::class);
        $this->assertInstanceOf(MailerInterface::class, $mailer);
        $mailer->send($email);
    }
}
