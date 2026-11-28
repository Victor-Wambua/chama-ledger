<?php

declare(strict_types=1);

namespace App\Mpesa\Gateway;

use App\Contracts\MpesaPromptService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Talks to the payments gateway (https://github.com/Victor-Wambua/mpesa-gateway) with a secret key
 * that lives only in the server's environment (GATEWAY_URL, GATEWAY_SECRET_KEY). It uses the
 * documented endpoints only: POST /v1/payments, GET /v1/payments/{id} and GET /v1/payments?reference=.
 */
final class HttpMpesaPromptService implements MpesaPromptService
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $secretKey,
        private readonly int $timeoutSeconds = 10,
    ) {}

    public function request(string $reference, int $amountKes, string $phone, string $description, string $idempotencyKey): GatewayPayment
    {
        $response = $this->send(fn (PendingRequest $http) => $http
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post($this->url('/v1/payments'), [
                'amount' => $amountKes,
                'phone' => $phone,
                'reference' => $reference,
                'description' => mb_substr($description, 0, 40),
            ]));

        return $this->payment($response);
    }

    public function find(string $paymentId): GatewayPayment
    {
        return $this->payment($this->send(fn (PendingRequest $http) => $http->get($this->url('/v1/payments/'.rawurlencode($paymentId)))));
    }

    public function findByReference(string $reference): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get($this->url('/v1/payments'), ['reference' => $reference, 'limit' => 20]));
        $items = $response->json('data.items');

        return is_array($items) ? array_values(array_map(fn (array $i) => GatewayPayment::fromArray($i), array_filter($items, 'is_array'))) : [];
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').$path;
    }

    /** @param callable(PendingRequest): Response $call */
    private function send(callable $call): Response
    {
        $http = Http::withToken($this->secretKey)->acceptJson()->timeout($this->timeoutSeconds)->withoutRedirecting();

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw new GatewayException(GatewayException::UNREACHABLE, 'The payment gateway could not be reached.');
        }

        if ($response->successful() && is_array($response->json('data'))) {
            return $response;
        }

        $message = (string) ($response->json('error.message') ?: "The gateway answered with HTTP {$response->status()}.");
        $code = (string) $response->json('error.code');

        throw match (true) {
            $response->status() === 429 => new GatewayException(GatewayException::RATE_LIMITED, 'The gateway is rate limiting requests. Wait a minute and try again.', max(1, min(600, (int) $response->header('Retry-After') ?: 30))),
            $code === 'amount_exceeds_key_cap' => new GatewayException(GatewayException::OVER_CAP, 'The gateway refused this amount as over the limit for the key in use.'),
            $code === 'reference_pending' => new GatewayException(GatewayException::REFERENCE_PENDING, 'A prompt for this request is already in flight.'),
            $response->status() === 401 => new GatewayException(GatewayException::UNAUTHORIZED, 'The gateway did not accept the key. Check GATEWAY_SECRET_KEY.'),
            $response->status() === 404 => new GatewayException(GatewayException::NOT_FOUND, 'The gateway has no such payment.'),
            $response->status() === 400, $response->status() === 409, $response->status() === 422 => new GatewayException(GatewayException::REJECTED, $message),
            default => new GatewayException(GatewayException::SERVER, 'The gateway had a problem and gave no usable answer.'),
        };
    }

    private function payment(Response $response): GatewayPayment
    {
        /** @var array<string, mixed> $data */
        $data = $response->json('data');
        $payment = GatewayPayment::fromArray($data);
        if ($payment->id === '' || $payment->status === '') {
            throw new GatewayException(GatewayException::SERVER, 'The gateway answered with something that is not a payment.');
        }

        return $payment;
    }
}
