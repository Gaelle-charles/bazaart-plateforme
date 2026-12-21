<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CoursePayment;
use App\Entity\Subscription;
use App\Repository\CoursePaymentRepository;
use App\Repository\SubscriptionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * PaymentHistoryRetentionService — efface l'historique des paiements des
 * comptes supprimés quand la loi ne demande plus de le garder (ADR-0042).
 *
 * Code de commerce, article L123-22 : les pièces comptables se gardent 10 ans à
 * compter de la clôture de l'exercice. L'exercice de Bazaart suivant l'année
 * civile, un paiement de 2026 se garde jusqu'au 31/12/2036 et s'efface à partir
 * du 01/01/2037. Rien ne s'efface donc avant 2037.
 *
 * Seuls les comptes supprimés sont concernés : tant que le compte existe, son
 * historique de paiements fait partie du compte.
 *
 * Ce qui est effacé (décision de Gaëlle du 21/12/2026) :
 *   - les paiements de formations, dont la dernière opération (paiement ou
 *     remboursement) date d'une année close depuis 10 ans ;
 *   - les abonnements terminés, dans les mêmes conditions (création, dernière
 *     mise à jour, fin de période et résiliation, toutes d'avant). Un abonnement
 *     qui n'est pas terminé n'est jamais effacé.
 *
 * Lancé chaque nuit par la commande app:rgpd:durees-de-conservation.
 */
class PaymentHistoryRetentionService
{
    /** Durée de conservation des pièces comptables, en années (Code de commerce, art. L123-22). */
    public const RETENTION_YEARS = 10;

    public function __construct(
        private readonly CoursePaymentRepository $coursePaymentRepository,
        private readonly SubscriptionRepository $subscriptionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * 1er janvier de l'année en cours moins 10 ans : ce qui date d'avant est
     * effacé. En 2037, la limite est le 01/01/2027 : les paiements de 2026 et
     * d'avant s'effacent.
     */
    public static function retentionLimit(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now
            ->setDate((int) $now->format('Y') - self::RETENTION_YEARS, 1, 1)
            ->setTime(0, 0);
    }

    /**
     * Ce qui est à effacer aujourd'hui, sans rien modifier.
     *
     * @return array{coursePayments: list<CoursePayment>, subscriptions: list<Subscription>}
     */
    public function expiredHistory(\DateTimeImmutable $now): array
    {
        $limit = self::retentionLimit($now);

        return [
            'coursePayments' => $this->coursePaymentRepository->findOfDeletedAccountsBefore($limit),
            'subscriptions' => $this->subscriptionRepository->findEndedOfDeletedAccountsBefore(
                $limit,
                AccountErasureService::ENDED_SUBSCRIPTION_STATUSES,
            ),
        ];
    }

    /**
     * Efface ce qui est à effacer aujourd'hui, en une seule fois : tout ou rien.
     *
     * Aucune autre table ne pointe vers ces lignes : les effacer ne touche à
     * rien d'autre (les inscriptions aux formations ont leur propre table).
     *
     * @return array{coursePayments: int, subscriptions: int}
     */
    public function purgeExpiredHistory(\DateTimeImmutable $now): array
    {
        $expired = $this->expiredHistory($now);

        foreach ([...$expired['coursePayments'], ...$expired['subscriptions']] as $row) {
            $this->entityManager->remove($row);
        }
        $this->entityManager->flush();

        $counts = [
            'coursePayments' => count($expired['coursePayments']),
            'subscriptions' => count($expired['subscriptions']),
        ];

        if ($counts['coursePayments'] + $counts['subscriptions'] > 0) {
            $this->logger->info('Historique de paiements de comptes supprimés effacé après 10 ans (ADR-0042).', $counts);
        }

        return $counts;
    }
}
