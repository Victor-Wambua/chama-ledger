<?php

declare(strict_types=1);

use App\Contracts\MpesaPromptService;
use App\Mpesa\Gateway\GatewayException;
use App\Mpesa\Gateway\HttpMpesaPromptService;
use App\Mpesa\Gateway\UnconfiguredPromptService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const FAKE_GATEWAY = 'https://gateway.test';

function paymentBody(array $over = []): array
{
    return ['data' => array_merge([
        'id' => 'pay_abc123', 'reference' => 'CONTRIB-7', 'amount' => 1500, 'currency' => 'KES', 'phone_masked' => '2547****001',
        'status' => 'pending', 'created_at' => '2026-03-10T09:00:00.000Z', 'updated_at' => '2026-03-10T09:00:00.000Z',
        'expires_at' => '2026-03-10T09:01:30.000Z', 'flags' => [],
    ], $over)];
}

beforeEach(function () {
    $this->http = new HttpMpesaPromptService(FAKE_GATEWAY.'/', 'sk_test_not_a_real_key');
});

it('creates a payment with the secret key, an idempotency key and only the documented fields', function () {
    Http::fake([FAKE_GATEWAY.'/v1/payments' => Http::response(paymentBody(), 202)]);

    $p = $this->http->request('CONTRIB-7', 1500, '+254700000001', 'Chama contribution', 'chama-ledger-key-1');

    Http::assertSent(function (Request $r): bool {
        return $r->method() === 'POST'
            && $r->url() === FAKE_GATEWAY.'/v1/payments'
            && $r->header('Authorization') === ['Bearer sk_test_not_a_real_key']
            && $r->header('Idempotency-Key') === ['chama-ledger-key-1']
            && $r->data() === ['amount' => 1500, 'phone' => '+254700000001', 'reference' => 'CONTRIB-7', 'description' => 'Chama contribution'];
    });
    expect($p->id)->toBe('pay_abc123')->and($p->status)->toBe('pending')->and($p->amountKes)->toBe(1500)->and($p->phoneMasked)->toBe('2547****001');
});

it('reads a payment and its receipt, result and flags', function () {
    Http::fake([FAKE_GATEWAY.'/v1/payments/pay_abc123' => Http::response(paymentBody(['status' => 'needs_review', 'mpesa_receipt' => 'UKSI33RRGY', 'result_code' => 0, 'result_desc' => 'ok', 'flags' => ['late_success']]))]);

    $p = $this->http->find('pay_abc123');

    expect($p->status)->toBe('needs_review')->and($p->receipt)->toBe('UKSI33RRGY')->and($p->resultCode)->toBe(0)->and($p->flags)->toBe(['late_success']);
});

it('lists payments by reference', function () {
    Http::fake([FAKE_GATEWAY.'/v1/payments*' => Http::response(['data' => ['items' => [paymentBody()['data']], 'next_cursor' => null]])]);

    $list = $this->http->findByReference('CONTRIB-7');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'reference=CONTRIB-7'));
    expect($list)->toHaveCount(1)->and($list[0]->reference)->toBe('CONTRIB-7');
});

it('turns gateway failures into plain exceptions', function (callable $fake, string $kind, bool $nothingCreated) {
    $fake();

    try {
        $this->http->request('CONTRIB-7', 1500, '+254700000001', 'x', 'key-12345678');
        $this->fail('expected an exception');
    } catch (GatewayException $e) {
        expect($e->kind)->toBe($kind)->and($e->nothingWasCreated())->toBe($nothingCreated);
    }
})->with([
    'rate limited' => [fn () => Http::fake(['*' => Http::response(['error' => ['code' => 'rate_limited', 'message' => 'x']], 429, ['Retry-After' => '12'])]), 'rate_limited', true],
    'over the key cap' => [fn () => Http::fake(['*' => Http::response(['error' => ['code' => 'amount_exceeds_key_cap', 'message' => 'x']], 422)]), 'over_cap', true],
    'validation' => [fn () => Http::fake(['*' => Http::response(['error' => ['code' => 'validation_error', 'message' => 'phone must be a Kenyan mobile number', 'field' => 'phone']], 422)]), 'rejected', true],
    'bad key' => [fn () => Http::fake(['*' => Http::response(['error' => ['code' => 'unauthorized', 'message' => 'x']], 401)]), 'unauthorized', true],
    'reference in flight' => [fn () => Http::fake(['*' => Http::response(['error' => ['code' => 'reference_pending', 'message' => 'x']], 409)]), 'reference_pending', false],
    'server error' => [fn () => Http::fake(['*' => Http::response('boom', 500)]), 'server', false],
    'unreachable' => [fn () => Http::fake(['*' => fn () => throw new ConnectionException('down')]), 'unreachable', false],
]);

it('reports the retry delay of a rate limit', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 'rate_limited', 'message' => 'x']], 429, ['Retry-After' => '12'])]);

    try {
        $this->http->find('pay_abc123');
    } catch (GatewayException $e) {
        expect($e->retryAfterSeconds)->toBe(12);
    }
});

it('rejects an answer that is not a payment', function () {
    Http::fake(['*' => Http::response(['data' => ['hello' => 'world']])]);

    expect(fn () => $this->http->find('pay_abc123'))->toThrow(GatewayException::class, 'not a payment');
});

it('binds the real client only when both settings are present', function () {
    config(['services.mpesa_gateway.url' => '', 'services.mpesa_gateway.secret_key' => '']);
    expect(app(MpesaPromptService::class))->toBeInstanceOf(UnconfiguredPromptService::class);

    config(['services.mpesa_gateway.url' => FAKE_GATEWAY, 'services.mpesa_gateway.secret_key' => 'sk_test_not_a_real_key']);
    expect(app(MpesaPromptService::class))->toBeInstanceOf(HttpMpesaPromptService::class);

    config(['services.mpesa_gateway.url' => FAKE_GATEWAY, 'services.mpesa_gateway.secret_key' => '']);
    expect(app(MpesaPromptService::class))->toBeInstanceOf(UnconfiguredPromptService::class);
});

it('says it is not set up and sends nothing when unconfigured', function () {
    Http::fake();

    expect(fn () => (new UnconfiguredPromptService)->request('CONTRIB-7', 1500, '+254700000001', 'x', 'key-12345678'))->toThrow(GatewayException::class, 'not set up');
    Http::assertNothingSent();
});

it('would fail loudly on a request nobody faked', function () {
    expect(fn () => $this->http->find('pay_abc123'))->toThrow(Exception::class);
});
