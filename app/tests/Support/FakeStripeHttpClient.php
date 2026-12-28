<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\CaseInsensitiveArray;

/**
 * FakeStripeHttpClient — remplace le réseau dans les tests : aucune requête ne part
 * vers le vrai Stripe.
 *
 * Le SDK Stripe envoie toutes ses requêtes par un client HTTP unique, partagé par
 * tout le processus (ApiRequestor::setHttpClient()). On y branche ce faux client :
 * il note chaque requête et renvoie, dans l'ordre, les réponses préparées par le
 * test. Une requête sans réponse préparée fait échouer le test.
 *
 * Usage :
 *   $stripe = FakeStripeHttpClient::install();
 *   $stripe->willRespond(200, ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'active']);
 *   … code testé …
 *   $stripe->requests;               // [['GET', '/v1/subscriptions/sub_1'], …]
 *   FakeStripeHttpClient::uninstall(); // dans tearDown()
 */
final class FakeStripeHttpClient implements ClientInterface
{
    /** @var list<array{0: string, 1: string}> méthode HTTP et chemin de chaque requête reçue */
    public array $requests = [];

    /** @var list<array{0: int, 1: array<string, mixed>}> réponses à renvoyer, dans l'ordre */
    private array $responses = [];

    public static function install(): self
    {
        $client = new self();
        ApiRequestor::setHttpClient($client);

        return $client;
    }

    /** Rend au SDK son vrai client HTTP (il le recrée au prochain appel). */
    public static function uninstall(): void
    {
        ApiRequestor::setHttpClient(null);
    }

    /**
     * Prépare la prochaine réponse : code HTTP et corps JSON.
     *
     * @param array<string, mixed> $body
     */
    public function willRespond(int $status, array $body): self
    {
        $this->responses[] = [$status, $body];

        return $this;
    }

    /**
     * @param string               $method
     * @param string               $absUrl
     * @param array<string>        $headers
     * @param array<string, mixed> $params
     * @param bool                 $hasFile
     * @param 'v1'|'v2'            $apiMode
     * @param null|int             $maxNetworkRetries
     *
     * @return array{0: string, 1: int, 2: CaseInsensitiveArray}
     */
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requests[] = [strtoupper($method), (string) parse_url($absUrl, PHP_URL_PATH)];

        if ($this->responses === []) {
            throw new \LogicException(sprintf('Requête Stripe inattendue : %s %s', strtoupper($method), $absUrl));
        }

        [$status, $body] = array_shift($this->responses);

        return [
            json_encode($body, JSON_THROW_ON_ERROR),
            $status,
            new CaseInsensitiveArray(['request-id' => 'req_test']),
        ];
    }
}
