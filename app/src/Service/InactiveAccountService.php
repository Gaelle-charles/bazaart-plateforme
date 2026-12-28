<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Exception\SubscriptionCancellationException;
use App\Repository\UserRepository;
use App\Service\Project\ProjectDateFormatter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/**
 * InactiveAccountService — comptes inactifs depuis 3 ans (ADR-0042).
 *
 * Décision de Gaëlle (21/12/2026), annoncée dans la politique de
 * confidentialité (section 4) :
 *   1. au bout de 3 ans sans connexion, la personne reçoit un e-mail ;
 *   2. sans connexion dans les 30 jours qui suivent, son compte est supprimé
 *      comme si elle l'avait demandé (RgpdService::anonymizeUser()) ;
 *   3. se reconnecter suffit à garder son compte : la connexion remet à zéro
 *      la date de l'e-mail (RecordLastLoginListener).
 *
 * Jamais concernés :
 *   - les comptes de l'équipe (ROLE_ADMIN, et ROLE_PROJECT, qui n'est pas
 *     hérité de ROLE_ADMIN, ADR-0037) ;
 *   - les comptes qui ont un abonnement en cours : la personne paie pour
 *     Bazaart, on ne supprime pas son compte.
 *
 * Avant le déploiement du 21/12/2026, la date de dernière connexion n'était pas
 * enregistrée : la migration Version20261221200000 la fixe au jour du
 * déploiement pour les comptes existants. Aucun e-mail ne part donc avant fin
 * 2029.
 *
 * Lancé chaque nuit par la commande app:rgpd:durees-de-conservation.
 */
class InactiveAccountService
{
    /** Durée sans connexion au bout de laquelle la personne est prévenue. */
    public const INACTIVITY_PERIOD = '3 years';

    /** Délai laissé pour se reconnecter après l'e-mail, en jours. */
    public const GRACE_DAYS = 30;

    /**
     * Nombre maximum d'e-mails envoyés en une nuit. Le jour où beaucoup de
     * comptes atteignent 3 ans en même temps (fin 2029 : tous ceux qui ne se sont
     * pas reconnectés depuis le déploiement), un envoi massif dépasserait le
     * quota quotidien du service d'e-mails (Brevo ou Resend) et bloquerait les
     * autres e-mails du site, comme le mot de passe oublié. Les suivants partent
     * les nuits d'après ; chacun garde ses 30 jours à compter de son propre e-mail.
     */
    public const MAX_WARNINGS_PER_RUN = 50;

    /** Rôles des comptes de l'équipe, jamais supprimés pour inactivité. */
    private const TEAM_ROLES = ['ROLE_ADMIN', 'ROLE_PROJECT'];

    private const FROM_EMAIL = 'noreply@bazaart.fr';
    private const FROM_NAME = 'Bazaart';

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly AccountErasureService $accountErasureService,
        private readonly RgpdService $rgpdService,
        private readonly MailerInterface $mailer,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Comptes à prévenir aujourd'hui : sans connexion depuis 3 ans, pas encore
     * prévenus, hors comptes jamais concernés. Au plus MAX_WARNINGS_PER_RUN.
     *
     * @return list<User>
     */
    public function accountsToWarn(\DateTimeImmutable $now): array
    {
        $inactiveSince = $now->modify('-' . self::INACTIVITY_PERIOD);

        $accounts = array_values(array_filter(
            $this->userRepository->findInactiveNotWarned($inactiveSince),
            fn (User $user): bool => !$this->isNeverConcerned($user),
        ));

        return array_slice($accounts, 0, self::MAX_WARNINGS_PER_RUN);
    }

    /**
     * Comptes à supprimer aujourd'hui : prévenus il y a 30 jours ou plus, sans
     * reconnexion depuis, et toujours concernés.
     *
     * @return list<User>
     */
    public function accountsToErase(\DateTimeImmutable $now): array
    {
        return array_values(array_filter(
            $this->userRepository->findWarnedOfInactivityBefore($this->erasureLimit($now)),
            fn (User $user): bool => !$this->isNeverConcerned($user) && !$this->loggedInSinceWarning($user),
        ));
    }

    /**
     * Envoie l'e-mail aux comptes à prévenir et note la date d'envoi.
     *
     * La date n'est notée qu'une fois l'e-mail parti : si l'envoi échoue, le
     * compte est repris la nuit suivante, et ses 30 jours ne commencent qu'à ce
     * moment-là.
     *
     * @return array{warned: list<User>, failed: list<User>}
     */
    public function warnInactiveAccounts(\DateTimeImmutable $now): array
    {
        $warned = [];
        $failed = [];

        foreach ($this->accountsToWarn($now) as $user) {
            if (!$this->sendWarning($user, $now)) {
                $failed[] = $user;
                continue;
            }

            $user->setInactivityWarningSentAt(\DateTime::createFromImmutable($now));
            // Un enregistrement par e-mail : si la commande s'arrête en route, les
            // personnes déjà prévenues ne reçoivent pas l'e-mail une deuxième fois.
            $this->entityManager->flush();
            $warned[] = $user;
        }

        return ['warned' => $warned, 'failed' => $failed];
    }

    /**
     * Supprime les comptes prévenus il y a 30 jours ou plus, sans reconnexion.
     *
     * Un compte devenu entre-temps « jamais concerné » (passé dans l'équipe,
     * abonnement souscrit) est gardé : la date de l'e-mail est remise à vide, il
     * sort du circuit.
     *
     * @return array{erased: list<User>, kept: list<User>, failed: list<User>}
     */
    public function eraseUnansweredAccounts(\DateTimeImmutable $now): array
    {
        $erased = [];
        $kept = [];
        $failed = [];

        foreach ($this->userRepository->findWarnedOfInactivityBefore($this->erasureLimit($now)) as $user) {
            if ($this->isNeverConcerned($user) || $this->loggedInSinceWarning($user)) {
                $user->setInactivityWarningSentAt(null);
                $this->entityManager->flush();
                $kept[] = $user;
                continue;
            }

            // Même effacement qu'une suppression demandée par la personne
            // (ADR-0041). L'id est lu avant : il sert au journal.
            $userId = $user->getId();
            try {
                $this->rgpdService->anonymizeUser($user);
                $erased[] = $user;
                $this->logger->info('Compte inactif supprimé (ADR-0042).', ['user_id' => $userId]);
            } catch (SubscriptionCancellationException $e) {
                // Rien n'a été modifié pour ce compte : il est repris la nuit suivante.
                $failed[] = $user;
                $this->logger->error('Compte inactif non supprimé : abonnement impossible à arrêter chez Stripe.', [
                    'user_id' => $userId,
                    'exception' => $e,
                ]);
            }
        }

        return ['erased' => $erased, 'kept' => $kept, 'failed' => $failed];
    }

    /**
     * Jour à partir duquel un compte prévenu est supprimé : 30 jours après
     * l'e-mail. C'est la date écrite dans l'e-mail.
     */
    public static function erasureDay(\DateTimeInterface $warningSentAt): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($warningSentAt)
            ->setTime(0, 0)
            ->modify(sprintf('+%d days', self::GRACE_DAYS));
    }

    /**
     * Comptes de l'équipe, ou avec un abonnement en cours : jamais supprimés
     * pour inactivité.
     */
    public function isNeverConcerned(User $user): bool
    {
        return array_intersect(self::TEAM_ROLES, $user->getRoles()) !== []
            || $this->accountErasureService->hasRunningSubscription($user);
    }

    /**
     * Un compte est supprimable le jour de erasureDay(), quelle que soit l'heure
     * de l'e-mail : on compare donc à minuit le lendemain, moins 30 jours.
     */
    private function erasureLimit(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->setTime(0, 0)->modify(sprintf('+1 day -%d days', self::GRACE_DAYS));
    }

    /**
     * Sécurité en plus : une connexion après l'e-mail remet déjà sa date à vide
     * (RecordLastLoginListener), ce cas ne devrait donc pas arriver.
     */
    private function loggedInSinceWarning(User $user): bool
    {
        $lastLogin = $user->getLastLoginAt();
        $warningSentAt = $user->getInactivityWarningSentAt();

        return $lastLogin !== null && $warningSentAt !== null && $lastLogin >= $warningSentAt;
    }

    private function sendWarning(User $user, \DateTimeImmutable $now): bool
    {
        $erasureDate = ProjectDateFormatter::long(self::erasureDay($now));

        $email = (new TemplatedEmail())
            ->from(new Address(self::FROM_EMAIL, self::FROM_NAME))
            ->to($user->getEmail())
            ->subject(sprintf('Connectez-vous avant le %s pour garder votre compte Bazaart', $erasureDate))
            ->htmlTemplate('emails/inactive_account_warning.html.twig')
            ->textTemplate('emails/inactive_account_warning.txt.twig')
            ->context([
                'greeting_name' => $this->greetingName($user),
                'erasure_date' => $erasureDate,
            ]);

        try {
            $this->mailer->send($email);

            return true;
        } catch (TransportExceptionInterface $e) {
            $this->logger->error('E-mail de compte inactif non envoyé, nouvel essai la nuit prochaine.', [
                'user_id' => $user->getId(),
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * Prénom pour le « Bonjour » : le prénom, sinon le nom d'affichage ou de
     * structure. Jamais l'e-mail (règle de Gaëlle du 21/12/2026). Sans aucun
     * nom, l'e-mail commence par « Bonjour, ».
     */
    private function greetingName(User $user): ?string
    {
        $candidates = [
            $user->getFirstName(),
            $user->getArtistProfile()?->getDisplayName(),
            $user->getOrganizationProfile()?->getName(),
        ];

        foreach ($candidates as $name) {
            if ($name !== null && trim($name) !== '') {
                return trim($name);
            }
        }

        return null;
    }
}
