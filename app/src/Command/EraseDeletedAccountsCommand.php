<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Exception\SubscriptionCancellationException;
use App\Repository\UserRepository;
use App\Service\AccountErasureService;
use App\Service\RgpdService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * app:rgpd:effacer-comptes-supprimes — finit d'effacer les comptes supprimés
 * avant le 21/12/2026 (ADR-0041).
 *
 * Avant cette date, une suppression de compte remplaçait l'e-mail et le mot de
 * passe, mais gardait le prénom, le nom, le profil (bio, photo, liens…), les
 * notifications, et laissait courir l'abonnement. Depuis, tout cela est effacé
 * à la suppression. Cette commande applique le même effacement aux comptes
 * supprimés avant, en rappelant RgpdService::anonymizeUser().
 *
 * L'EFFACEMENT EST IRRÉVERSIBLE. Il ne se lance qu'avec l'accord explicite de
 * Gaëlle, après une sauvegarde de la base. C'est pour cela que ce n'est pas une
 * migration Doctrine : une migration part toute seule au déploiement.
 *
 * EXEMPLES (sur le serveur, dans le conteneur PHP) :
 *
 *   # 1. Voir ce qui reste à effacer, sans rien modifier
 *   php bin/console app:rgpd:effacer-comptes-supprimes
 *
 *   # 2. Après une sauvegarde de la base : effacer (une confirmation est demandée)
 *   php bin/console app:rgpd:effacer-comptes-supprimes --force
 *
 * Depuis l'hôte, lancer l'effacement avec « docker exec -it » : sans terminal,
 * la question de confirmation ne peut pas être posée et la commande abandonne
 * sans rien modifier. Pour effacer sans question (script), il faut ajouter
 * --no-interaction en plus de --force : deux options explicites.
 *
 * Chaque compte est traité dans sa propre transaction. Si l'abonnement d'un
 * compte ne peut pas être arrêté chez Stripe, ce compte est laissé intact et
 * signalé ; on peut relancer la commande plus tard, elle ne reprend que ce qui
 * reste.
 */
#[AsCommand(
    name: 'app:rgpd:effacer-comptes-supprimes',
    description: 'Efface les données personnelles restées dans les comptes supprimés avant le 21/12/2026 (ADR-0041).',
)]
class EraseDeletedAccountsCommand extends Command
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly AccountErasureService $accountErasureService,
        private readonly RgpdService $rgpdService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'force',
            null,
            InputOption::VALUE_NONE,
            'Efface pour de bon. Sans cette option, la commande liste seulement ce qui reste, sans rien modifier.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // ── Ce qui reste à effacer ────────────────────────────────────────────
        /** @var list<array{0: User, 1: list<string>}> $pending */
        $pending = [];
        foreach ($this->userRepository->findAnonymized() as $user) {
            $remaining = $this->accountErasureService->remainingPersonalData($user);
            if ($remaining !== []) {
                $pending[] = [$user, $remaining];
            }
        }

        if ($pending === []) {
            $io->success('Aucun compte supprimé ne garde de données personnelles. Rien à faire.');

            return Command::SUCCESS;
        }

        $io->table(
            ['Compte n°', 'Supprimé le', 'Reste à effacer'],
            array_map(static fn (array $row): array => [
                $row[0]->getId(),
                $row[0]->getAnonymizedAt()?->format('d/m/Y'),
                implode(', ', $row[1]),
            ], $pending),
        );

        if (!$input->getOption('force')) {
            $io->note([
                sprintf('%d compte(s) à effacer. Rien n\'a été modifié.', count($pending)),
                'Pour effacer : sauvegarder la base, puis relancer avec --force. L\'effacement est irréversible.',
            ]);

            return Command::SUCCESS;
        }

        // ── Effacement ────────────────────────────────────────────────────────
        // Une dernière confirmation, sauf si --no-interaction est écrit en toutes
        // lettres. Sans terminal (docker exec sans -it), Symfony passe de lui-même
        // en mode non interactif : la question renvoie alors « non » et rien n'est
        // modifié. On ne veut pas qu'un oubli de -it vaille accord.
        $confirmedByOption = $input->hasParameterOption(['--no-interaction', '-n'], true);
        if (!$confirmedByOption && !$io->askQuestion(new ConfirmationQuestion(
            sprintf('Effacer définitivement les données de ces %d compte(s) ? La base a-t-elle été sauvegardée ? (oui/non)', count($pending)),
            false,
            '/^(o|y)/i',
        ))) {
            $io->warning('Abandon : rien n\'a été modifié.');

            return Command::SUCCESS;
        }

        $erased = 0;
        $failed = 0;
        foreach ($pending as [$user]) {
            try {
                $this->rgpdService->anonymizeUser($user);
                ++$erased;
                $io->writeln(sprintf('Compte n°%d : données effacées.', $user->getId()));
            } catch (SubscriptionCancellationException) {
                ++$failed;
                $io->error(sprintf(
                    'Compte n°%d : l\'abonnement n\'a pas pu être arrêté chez Stripe. Rien n\'a été effacé pour ce compte ; relancer la commande plus tard.',
                    $user->getId(),
                ));
            }
        }

        if ($failed > 0) {
            $io->warning(sprintf('%d compte(s) effacé(s), %d laissé(s) intact(s) (voir ci-dessus).', $erased, $failed));

            return Command::FAILURE;
        }

        $io->success(sprintf('%d compte(s) effacé(s).', $erased));

        return Command::SUCCESS;
    }
}
