<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CreatorPayoutProfile;
use App\Entity\User;
use App\Repository\CreatorPayoutProfileRepository;
use App\Service\Project\ProjectDateFormatter;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/**
 * CreatorPayoutRetentionService — efface les coordonnées de versement 6 mois
 * après le dernier versement (ADR-0044, décision de Gaëlle du 28/12/2026).
 *
 * La page « Mes coordonnées de versement » promet : « Elles seront supprimées sur
 * ta demande ou 6 mois après le dernier versement. » Pour que le site connaisse
 * ce dernier versement, l'équipe note chaque virement avec le bouton « Noter le
 * versement » de /admin/versements (CreatorPayoutService::recordPayout()).
 *
 * Chaque nuit, app:rgpd:durees-de-conservation appelle eraseExpired() : le
 * dossier dont le dernier versement date de 6 mois est effacé en entier (pièce
 * d'identité, titulaire, IBAN, BIC, SIRET) par CreatorPayoutService::erase(),
 * puis le créateur reçoit un court e-mail qui le lui dit, pour qu'il pense à
 * redonner ses coordonnées avant un prochain versement.
 *
 * Un dossier sans versement noté n'est jamais effacé ici : il reste jusqu'à la
 * demande du créateur (bouton « Effacer ce dossier » de l'admin) ou la
 * suppression de son compte.
 */
class CreatorPayoutRetentionService
{
    /** Délai promis sur la page « Mes coordonnées de versement ». */
    public const RETENTION_MONTHS = 6;

    private const FROM_EMAIL = 'noreply@bazaart.fr';
    private const FROM_NAME = 'Bazaart';

    public function __construct(
        private readonly CreatorPayoutProfileRepository $profileRepository,
        private readonly CreatorPayoutService $payoutService,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Jour où le dossier est effacé s'il n'y a pas de nouveau versement : le même
     * jour du mois, 6 mois plus tard, dès minuit. Un mois trop court ne déborde
     * pas sur le suivant : un versement du 31 août donne le 28 février (le 29 les
     * années bissextiles), jamais le 2 ou le 3 mars, qui dépasserait les 6 mois.
     */
    public static function erasureDay(\DateTimeInterface $lastPayoutAt): \DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromInterface($lastPayoutAt)->setTime(0, 0);
        $month = $day->modify(sprintf('first day of +%d months', self::RETENTION_MONTHS));

        return $month->setDate(
            (int) $month->format('Y'),
            (int) $month->format('n'),
            min((int) $day->format('j'), (int) $month->format('t')),
        );
    }

    /** Jour d'effacement prévu, ou null sans dossier ou sans versement noté. */
    public function erasureDayOf(?CreatorPayoutProfile $profile): ?\DateTimeImmutable
    {
        $lastPayoutAt = $profile?->getLastPayoutAt();

        return $lastPayoutAt !== null ? self::erasureDay($lastPayoutAt) : null;
    }

    /**
     * Jours d'effacement prévus, par numéro de dossier, pour la liste de l'admin.
     *
     * @param iterable<CreatorPayoutProfile> $profiles
     *
     * @return array<int, \DateTimeImmutable> Seulement les dossiers qui ont un versement noté
     */
    public function erasureDaysOf(iterable $profiles): array
    {
        $days = [];
        foreach ($profiles as $profile) {
            $day = $this->erasureDayOf($profile);
            if ($day !== null && $profile->getId() !== null) {
                $days[$profile->getId()] = $day;
            }
        }

        return $days;
    }

    /**
     * Dossiers à effacer maintenant : leur jour d'effacement est arrivé.
     *
     * @return list<CreatorPayoutProfile>
     */
    public function profilesToErase(\DateTimeImmutable $now): array
    {
        $due = [];
        foreach ($this->profileRepository->findWithPayout() as $profile) {
            $erasureDay = $this->erasureDayOf($profile);
            if ($erasureDay !== null && $erasureDay <= $now) {
                $due[] = $profile;
            }
        }

        return $due;
    }

    /**
     * Efface les dossiers dont le jour d'effacement est arrivé, puis prévient
     * chaque créateur par e-mail.
     *
     * Les comptes sont rendus, pas les dossiers : un dossier effacé n'a plus de
     * numéro, le compte, lui, reste.
     *
     * @return array{erased: list<User>, failed: list<User>, notNotified: list<User>}
     *   erased      : dossiers effacés ;
     *   failed      : pièce d'identité impossible à supprimer du disque, rien n'a
     *                 été effacé, nouvel essai la nuit suivante ;
     *   notNotified : dossiers bien effacés dont l'e-mail n'est pas parti.
     */
    public function eraseExpired(\DateTimeImmutable $now): array
    {
        $result = ['erased' => [], 'failed' => [], 'notNotified' => []];

        foreach ($this->profilesToErase($now) as $profile) {
            // Lus avant l'effacement : le dossier disparaît, le compte reste.
            $user = $profile->getUser();
            $lastPayoutAt = $profile->getLastPayoutAt();
            if ($lastPayoutAt === null) {
                continue; // déjà écarté par profilesToErase()
            }

            if (!$this->payoutService->erase($profile)) {
                $this->logger->error('Pièce d\'identité impossible à supprimer du disque : dossier de versement non effacé, nouvel essai la nuit prochaine.', [
                    'user_id' => $user->getId(),
                ]);
                $result['failed'][] = $user;

                continue;
            }

            $this->logger->info('Dossier de versement effacé, 6 mois après le dernier versement.', [
                'user_id' => $user->getId(),
            ]);
            $result['erased'][] = $user;

            if (!$this->notifyCreator($user, $lastPayoutAt)) {
                $result['notNotified'][] = $user;
            }
        }

        return $result;
    }

    /**
     * E-mail au créateur : ses coordonnées sont effacées. Un échec n'empêche rien
     * (le dossier est déjà effacé) : il est seulement noté dans le journal.
     */
    private function notifyCreator(User $user, \DateTimeInterface $lastPayoutAt): bool
    {
        $email = (new TemplatedEmail())
            ->from(new Address(self::FROM_EMAIL, self::FROM_NAME))
            ->to($user->getEmail())
            ->subject('Tes coordonnées de versement ont été effacées')
            ->htmlTemplate('emails/payout_details_erased.html.twig')
            ->textTemplate('emails/payout_details_erased.txt.twig')
            ->context([
                'greeting_name' => $user->getGreetingName(),
                'last_payout_date' => ProjectDateFormatter::long($lastPayoutAt),
            ]);

        try {
            $this->mailer->send($email);

            return true;
        } catch (TransportExceptionInterface $e) {
            $this->logger->error('E-mail « coordonnées de versement effacées » non envoyé ; le dossier est bien effacé.', [
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);

            return false;
        }
    }
}
