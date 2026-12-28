<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\Course;
use App\Entity\CoursePayment;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\CourseLevel;
use App\Service\PaymentHistoryRetentionService;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * PaymentHistoryRetentionTest — historique des paiements des comptes supprimés,
 * effacé 10 ans après la fin de l'année du paiement (ADR-0042), par la commande
 * de nuit app:rgpd:durees-de-conservation.
 *
 * Code de commerce, article L123-22 : 10 ans à compter de la clôture de
 * l'exercice, qui suit l'année civile. Un paiement de 2026 s'efface donc à
 * partir du 01/01/2037.
 *
 * SCÉNARIOS :
 *   1. Paiements de formations d'un compte supprimé : effacés quand leur année
 *      est close depuis 10 ans ; un remboursement plus récent les garde ; ceux
 *      d'un compte qui existe ne sont jamais effacés
 *   2. Abonnements : terminés et anciens, effacés ; fin de période trop récente
 *      ou abonnement pas terminé : gardés
 *   3. Dates limites, à dates fixes : un paiement du 31/12/2026 est gardé le
 *      31/12/2036, effacé le 01/01/2037
 *   4. --dry-run : compte ce qui serait effacé, n'efface rien
 */
final class PaymentHistoryRetentionTest extends AbstractE2ETestCase
{
    private Course $course;

    /** Année en cours : la commande compte à partir d'aujourd'hui. */
    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();
        $this->year = (int) date('Y');

        $this->course = (new Course())
            ->setSlug('financer-son-album-test-conservation')
            ->setTitle('Financer son premier album')
            ->setDescription('Formation de test pour les durées de conservation.')
            ->setInstructorName('Formatrice Test')
            ->setLevel(CourseLevel::BEGINNER)
            ->setIsPublished(true)
            ->setPublishedAt(new \DateTime('-1 day'));
        $this->em->persist($this->course);
        $this->em->flush();
    }

    // ─── 1. Paiements de formations ──────────────────────────────────────────

    public function testPaiementsDeFormations_EffacesQuandLeurAnneeEstCloseDepuis10Ans(): void
    {
        $deleted = $this->deletedAccount('compte.supprime@test.fr');
        $expired = $this->payment($deleted, sprintf('%d-12-31 23:59:59', $this->year - 11));
        $stillKept = $this->payment($deleted, sprintf('%d-01-01 00:00:00', $this->year - 10));
        $refundedLater = $this->payment(
            $deleted,
            sprintf('%d-06-01 10:00:00', $this->year - 11),
            sprintf('%d-02-01 10:00:00', $this->year - 10),
        );
        $active = $this->createArtistUser('compte.actif@test.fr');
        $activeAccountPayment = $this->payment($active, sprintf('%d-06-01 10:00:00', $this->year - 15));

        [$code, $display] = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('Effacé(s) : 1 paiement(s) de formation, 0 abonnement(s).', $display);
        $this->assertNull($this->em->find(CoursePayment::class, $expired), 'Année close depuis plus de 10 ans : effacé.');
        $this->assertNotNull($this->em->find(CoursePayment::class, $stillKept));
        $this->assertNotNull($this->em->find(CoursePayment::class, $refundedLater), 'Le remboursement compte comme une opération.');
        $this->assertNotNull(
            $this->em->find(CoursePayment::class, $activeAccountPayment),
            'Tant que le compte existe, ses paiements restent.',
        );
    }

    // ─── 2. Abonnements ──────────────────────────────────────────────────────

    public function testAbonnements_TerminesEtAnciensEffaces_JamaisEnCours(): void
    {
        $deleted = $this->deletedAccount('ancienne.abonnee@test.fr');
        $old = sprintf('%d-03-01 10:00:00', $this->year - 12);
        $lastYearToErase = sprintf('%d-05-01 10:00:00', $this->year - 11);

        $expired = $this->subscription($deleted, 'canceled', $old, $lastYearToErase, $lastYearToErase);
        $periodEndTooRecent = $this->subscription(
            $deleted,
            'canceled',
            $old,
            $lastYearToErase,
            sprintf('%d-01-15 10:00:00', $this->year - 10),
        );
        $notEnded = $this->subscription($deleted, 'past_due', $old, $lastYearToErase, $lastYearToErase);

        [$code, $display] = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('Effacé(s) : 0 paiement(s) de formation, 1 abonnement(s).', $display);
        $this->assertNull($this->em->find(Subscription::class, $expired));
        $this->assertNotNull($this->em->find(Subscription::class, $periodEndTooRecent));
        $this->assertNotNull($this->em->find(Subscription::class, $notEnded), 'Un abonnement pas terminé n\'est jamais effacé.');
    }

    // ─── 3. Dates limites ────────────────────────────────────────────────────

    public function testDatesLimites_GardeLe31Decembre2036_EffaceLe1erJanvier2037(): void
    {
        /** @var PaymentHistoryRetentionService $service */
        $service = static::getContainer()->get(PaymentHistoryRetentionService::class);
        $deleted = $this->deletedAccount('paiement.2026@test.fr');
        $paymentId = $this->payment($deleted, '2026-12-31 23:59:59');
        $payment = $this->em->find(CoursePayment::class, $paymentId);

        $this->assertSame([], $service->expiredHistory(new \DateTimeImmutable('2036-12-31 23:59:59'))['coursePayments']);
        $this->assertSame([$payment], $service->expiredHistory(new \DateTimeImmutable('2037-01-01 00:00:00'))['coursePayments']);
    }

    // ─── 4. Simulation ───────────────────────────────────────────────────────

    public function testDryRun_CompteSansRienEffacer(): void
    {
        $deleted = $this->deletedAccount('simulation@test.fr');
        $paymentId = $this->payment($deleted, sprintf('%d-06-01 10:00:00', $this->year - 12));

        [$code, $display] = $this->runCommand(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('1 paiement(s) de formation, 0 abonnement(s).', $display);
        $this->assertNotNull($this->em->find(CoursePayment::class, $paymentId));
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /** Compte supprimé, comme après RgpdService::anonymizeUser(). */
    private function deletedAccount(string $email): User
    {
        $user = $this->createArtistUser($email);
        $user->setEmail(sprintf('anonymise_%d@bazaart-deleted.fr', $user->getId()))
            ->setRoles(['ROLE_USER'])
            ->setIsVerified(false)
            ->setAnonymizedAt(new \DateTime('-1 year'));
        $this->em->flush();

        return $user;
    }

    /**
     * Paiement de formation daté de $createdAt (la date est posée à
     * l'enregistrement : on la remplace ensuite en base).
     *
     * @return int l'id du paiement
     */
    private function payment(User $user, string $createdAt, ?string $refundedAt = null): int
    {
        // Relus : l'outil vide la mémoire de Doctrine après chaque paiement.
        $user = $this->em->find(User::class, $user->getId());
        $course = $this->em->find(Course::class, $this->course->getId());
        $this->assertInstanceOf(User::class, $user);
        $this->assertInstanceOf(Course::class, $course);

        $payment = (new CoursePayment())
            ->setUser($user)
            ->setCourse($course)
            ->setAmountInCents(4900)
            ->setStatus($refundedAt === null ? 'completed' : 'refunded');
        $this->em->persist($payment);
        $this->em->flush();

        $this->em->getConnection()->executeStatement(
            'UPDATE course_payments SET created_at = :createdAt, refunded_at = :refundedAt WHERE id = :id',
            ['createdAt' => $createdAt, 'refundedAt' => $refundedAt, 'id' => $payment->getId()],
        );
        $this->em->clear();

        return (int) $payment->getId();
    }

    /**
     * Abonnement dont les dates sont posées en base (création et mise à jour
     * sont remplies à l'enregistrement).
     *
     * @return int l'id de l'abonnement
     */
    private function subscription(
        User $user,
        string $status,
        string $createdAt,
        string $updatedAndCanceledAt,
        string $currentPeriodEnd,
    ): int {
        $user = $this->em->find(User::class, $user->getId());
        $this->assertInstanceOf(User::class, $user);

        $subscription = (new Subscription())
            ->setUser($user)
            ->setStripeSubscriptionId(sprintf('sub_test_%s', bin2hex(random_bytes(4))))
            ->setStripeCustomerId('cus_test_conservation')
            ->setPlan('monthly')
            ->setStatus($status)
            ->setCurrentPeriodEnd(new \DateTime($currentPeriodEnd));
        $this->em->persist($subscription);
        $this->em->flush();

        $this->em->getConnection()->executeStatement(
            'UPDATE subscriptions SET created_at = :createdAt, updated_at = :updatedAt, canceled_at = :canceledAt WHERE id = :id',
            [
                'createdAt' => $createdAt,
                'updatedAt' => $updatedAndCanceledAt,
                'canceledAt' => $status === 'canceled' ? $updatedAndCanceledAt : null,
                'id' => $subscription->getId(),
            ],
        );
        $this->em->clear();

        return (int) $subscription->getId();
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{0: int, 1: string}
     */
    private function runCommand(array $options = []): array
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:rgpd:durees-de-conservation'));
        $code = $tester->execute($options, ['interactive' => false]);
        $this->em->clear();

        return [$code, $tester->getDisplay()];
    }
}
