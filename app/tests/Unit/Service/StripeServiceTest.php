<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\StripeService;
use App\Tests\Support\FakeStripeHttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Stripe\Exception\ApiErrorException;

/**
 * StripeServiceTest — arrêt d'un abonnement à la suppression d'un compte.
 *
 * Aucune requête ne part vers Stripe : FakeStripeHttpClient joue le rôle du
 * réseau et note les requêtes que le SDK aurait envoyées.
 *
 * SCÉNARIOS :
 *   1. Abonnement actif → lu, puis annulé (DELETE)
 *   2. Abonnement déjà annulé → lu seulement, rien n'est envoyé
 *   3. Abonnement inconnu de Stripe → aucune erreur, rien n'est envoyé
 *   4. Stripe en panne → l'erreur remonte (la suppression du compte s'arrêtera)
 */
#[CoversClass(StripeService::class)]
final class StripeServiceTest extends TestCase
{
    private FakeStripeHttpClient $stripe;
    private StripeService $service;

    protected function setUp(): void
    {
        $this->stripe = FakeStripeHttpClient::install();
        $this->service = new StripeService('sk_test_faux', 'whsec_faux', 'price_mensuel', 'price_annuel', new NullLogger());
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();
    }

    public function testCancelSubscription_Actif_LuPuisAnnule(): void
    {
        $this->stripe
            ->willRespond(200, ['id' => 'sub_kemi', 'object' => 'subscription', 'status' => 'active'])
            ->willRespond(200, ['id' => 'sub_kemi', 'object' => 'subscription', 'status' => 'canceled']);

        $this->service->cancelSubscription('sub_kemi');

        $this->assertSame([
            ['GET', '/v1/subscriptions/sub_kemi'],
            ['DELETE', '/v1/subscriptions/sub_kemi'],
        ], $this->stripe->requests);
    }

    public function testCancelSubscription_DejaAnnule_RienNestEnvoye(): void
    {
        $this->stripe->willRespond(200, ['id' => 'sub_kemi', 'object' => 'subscription', 'status' => 'canceled']);

        $this->service->cancelSubscription('sub_kemi');

        $this->assertSame([['GET', '/v1/subscriptions/sub_kemi']], $this->stripe->requests);
    }

    public function testCancelSubscription_InconnuDeStripe_SansErreur(): void
    {
        $this->stripe->willRespond(404, ['error' => [
            'type'    => 'invalid_request_error',
            'code'    => 'resource_missing',
            'message' => "No such subscription: 'sub_kemi'",
        ]]);

        $this->service->cancelSubscription('sub_kemi');

        $this->assertSame([['GET', '/v1/subscriptions/sub_kemi']], $this->stripe->requests);
    }

    public function testCancelSubscription_StripeEnPanne_LErreurRemonte(): void
    {
        $this->stripe->willRespond(500, ['error' => [
            'type'    => 'api_error',
            'message' => 'Erreur interne de Stripe',
        ]]);

        $this->expectException(ApiErrorException::class);
        $this->service->cancelSubscription('sub_kemi');
    }
}
