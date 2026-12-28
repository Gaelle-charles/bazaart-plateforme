<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\CreatorPayoutProfile;
use App\Entity\User;
use App\Service\CreatorPayoutRetentionService;
use App\Service\InactiveAccountService;
use App\Service\PaymentHistoryRetentionService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * app:rgpd:durees-de-conservation — applique chaque nuit les durées de
 * conservation annoncées dans la politique de confidentialité (ADR-0042).
 *
 * Dans l'ordre :
 *   1. supprime les comptes prévenus il y a 30 jours qui ne se sont pas
 *      reconnectés, comme une suppression demandée par la personne ;
 *   2. prévient par e-mail les comptes sans connexion depuis 3 ans
 *      (50 au plus par nuit) ;
 *   3. efface l'historique des paiements des comptes supprimés, 10 ans après la
 *      fin de l'année du paiement ;
 *   4. efface les dossiers de versement (coordonnées bancaires, SIRET, pièce
 *      d'identité) 6 mois après le dernier versement noté par l'équipe, et
 *      prévient chaque créateur par e-mail (ADR-0044).
 *
 * Décision de Gaëlle du 21/12/2026 : tout se fait automatiquement. Rien ne part
 * avant fin 2029 pour les comptes, avant 2037 pour les paiements. Les comptes de
 * l'équipe et ceux qui ont un abonnement en cours ne sont jamais supprimés pour
 * inactivité. Le 28/12/2026, elle a choisi de tenir la promesse de la page « Mes
 * coordonnées de versement » : effacement 6 mois après le dernier versement.
 * Les règles sont dans InactiveAccountService, PaymentHistoryRetentionService et
 * CreatorPayoutRetentionService ; la commande ne fait que les lancer et rendre
 * compte.
 *
 * Contrairement à app:rgpd:effacer-comptes-supprimes, aucune question n'est
 * posée : la commande tourne la nuit, sans personne devant. Chaque suppression a
 * été annoncée à la personne par e-mail 30 jours avant.
 *
 * EXEMPLES (sur le serveur, dans le conteneur PHP) :
 *
 *   # Voir ce qui serait fait, sans rien envoyer ni modifier
 *   php bin/console app:rgpd:durees-de-conservation --dry-run
 *
 *   # Appliquer (c'est ce que lance le cron)
 *   php bin/console app:rgpd:durees-de-conservation
 *
 * Cron (crontab de root sur le serveur, voir docs/scraping-cron.md), chaque jour
 * à 12 h UTC, soit 8 h en Guadeloupe :
 *   0 12 * * * /usr/bin/docker exec bazaart_platform_app php bin/console app:rgpd:durees-de-conservation --env=prod >> /var/log/bazaart-rgpd.log 2>&1
 *
 * Le journal ne contient que des numéros de compte, jamais d'e-mail ni de nom.
 * Code de sortie : échec si un e-mail de compte inactif n'a pas pu partir, si un
 * compte n'a pas pu être supprimé ou si une pièce d'identité n'a pas pu être
 * effacée du disque ; ils sont repris la nuit suivante.
 */
#[AsCommand(
    name: 'app:rgpd:durees-de-conservation',
    description: 'Comptes inactifs depuis 3 ans, paiements de plus de 10 ans des comptes supprimés (ADR-0042) et dossiers de versement 6 mois après le dernier versement (ADR-0044). À lancer chaque nuit.',
)]
class ApplyRetentionPeriodsCommand extends Command
{
    public function __construct(
        private readonly InactiveAccountService $inactiveAccountService,
        private readonly PaymentHistoryRetentionService $paymentHistoryRetentionService,
        private readonly CreatorPayoutRetentionService $creatorPayoutRetentionService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Montre ce qui serait fait, sans envoyer d\'e-mail ni rien modifier.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $now = new \DateTimeImmutable();
        $dryRun = (bool) $input->getOption('dry-run');

        $io->title(sprintf(
            'Durées de conservation RGPD — %s%s',
            $now->format('d/m/Y H:i'),
            $dryRun ? ' — SIMULATION, rien n\'est modifié' : '',
        ));

        return $dryRun ? $this->simulate($io, $now) : $this->apply($io, $now);
    }

    private function simulate(SymfonyStyle $io, \DateTimeImmutable $now): int
    {
        $io->section('1. Comptes à supprimer (prévenus il y a 30 jours, sans reconnexion)');
        $this->listAccounts($io, $this->inactiveAccountService->accountsToErase($now));

        $io->section('2. Comptes à prévenir par e-mail (sans connexion depuis 3 ans)');
        $this->listAccounts($io, $this->inactiveAccountService->accountsToWarn($now));

        $io->section('3. Paiements de comptes supprimés à effacer (plus de 10 ans)');
        $expired = $this->paymentHistoryRetentionService->expiredHistory($now);
        $io->text(sprintf(
            '%d paiement(s) de formation, %d abonnement(s).',
            count($expired['coursePayments']),
            count($expired['subscriptions']),
        ));

        $io->section('4. Dossiers de versement à effacer (6 mois après le dernier versement)');
        $this->listPayoutProfiles($io, $this->creatorPayoutRetentionService->profilesToErase($now));

        $io->note('Simulation : aucun e-mail envoyé, rien n\'a été modifié.');

        return Command::SUCCESS;
    }

    private function apply(SymfonyStyle $io, \DateTimeImmutable $now): int
    {
        $io->section('1. Comptes inactifs prévenus il y a 30 jours');
        $erasure = $this->inactiveAccountService->eraseUnansweredAccounts($now);
        $io->text([
            sprintf('Supprimé(s) : %s', $this->ids($erasure['erased'])),
            sprintf('Gardé(s), plus concerné(s) : %s', $this->ids($erasure['kept'])),
        ]);
        if ($erasure['failed'] !== []) {
            $io->error(sprintf(
                'Non supprimé(s), abonnement impossible à arrêter chez Stripe : %s. Rien n\'a été modifié pour eux ; nouvel essai la nuit prochaine.',
                $this->ids($erasure['failed']),
            ));
        }

        $io->section('2. Comptes sans connexion depuis 3 ans');
        $warning = $this->inactiveAccountService->warnInactiveAccounts($now);
        $io->text(sprintf('Prévenu(s) par e-mail : %s', $this->ids($warning['warned'])));
        if ($warning['failed'] !== []) {
            $io->error(sprintf(
                'E-mail non parti : %s. Nouvel essai la nuit prochaine ; leurs 30 jours ne commencent qu\'à l\'envoi.',
                $this->ids($warning['failed']),
            ));
        }

        $io->section('3. Paiements de comptes supprimés de plus de 10 ans');
        $purge = $this->paymentHistoryRetentionService->purgeExpiredHistory($now);
        $io->text(sprintf(
            'Effacé(s) : %d paiement(s) de formation, %d abonnement(s).',
            $purge['coursePayments'],
            $purge['subscriptions'],
        ));

        $io->section('4. Dossiers de versement, 6 mois après le dernier versement');
        $payouts = $this->creatorPayoutRetentionService->eraseExpired($now);
        $io->text(sprintf('Effacé(s), compte(s) : %s', $this->ids($payouts['erased'])));
        if ($payouts['notNotified'] !== []) {
            $io->warning(sprintf(
                'E-mail non parti : %s. Leur dossier est bien effacé.',
                $this->ids($payouts['notNotified']),
            ));
        }
        if ($payouts['failed'] !== []) {
            $io->error(sprintf(
                'Non effacé(s), pièce d\'identité impossible à supprimer du disque : %s. Rien n\'a été effacé pour eux ; nouvel essai la nuit prochaine.',
                $this->ids($payouts['failed']),
            ));
        }

        if ($erasure['failed'] !== [] || $warning['failed'] !== [] || $payouts['failed'] !== []) {
            return Command::FAILURE;
        }

        $io->success('Terminé.');

        return Command::SUCCESS;
    }

    /**
     * @param list<User> $accounts
     */
    private function listAccounts(SymfonyStyle $io, array $accounts): void
    {
        if ($accounts === []) {
            $io->text('Aucun.');

            return;
        }

        $io->table(
            ['Compte n°', 'Dernière connexion', 'Prévenu le'],
            array_map(static fn (User $user): array => [
                $user->getId(),
                $user->getLastLoginAt()?->format('d/m/Y') ?? 'jamais (créé le ' . $user->getCreatedAt()?->format('d/m/Y') . ')',
                $user->getInactivityWarningSentAt()?->format('d/m/Y') ?? '—',
            ], $accounts),
        );
    }

    /**
     * Les dossiers à effacer, par numéro de compte : jamais d'e-mail, de nom ni
     * d'IBAN dans le journal.
     *
     * @param list<CreatorPayoutProfile> $profiles
     */
    private function listPayoutProfiles(SymfonyStyle $io, array $profiles): void
    {
        if ($profiles === []) {
            $io->text('Aucun.');

            return;
        }

        $io->table(
            ['Compte n°', 'Dernier versement', 'Effacement prévu le'],
            array_map(static fn (CreatorPayoutProfile $profile): array => [
                $profile->getUser()->getId(),
                $profile->getLastPayoutAt()?->format('d/m/Y') ?? '—',
                $profile->getLastPayoutAt() !== null
                    ? CreatorPayoutRetentionService::erasureDay($profile->getLastPayoutAt())->format('d/m/Y')
                    : '—',
            ], $profiles),
        );
    }

    /**
     * Numéros de compte, pour le journal : jamais d'e-mail ni de nom.
     *
     * @param list<User> $accounts
     */
    private function ids(array $accounts): string
    {
        if ($accounts === []) {
            return 'aucun';
        }

        return implode(', ', array_map(static fn (User $user): string => 'n°' . $user->getId(), $accounts));
    }
}
