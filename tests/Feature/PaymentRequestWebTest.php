<?php

declare(strict_types=1);

use App\Contracts\MpesaPromptService;
use App\Enums\PaymentRequestStatus;
use App\Models\Contribution;
use App\Models\PaymentRequest;
use App\Mpesa\Gateway\GatewayException;
use Tests\Support\FakeMpesaPromptService;

beforeEach(function () {
    $this->fake = new FakeMpesaPromptService;
    $this->app->instance(MpesaPromptService::class, $this->fake);
    config(['services.mpesa_gateway.url' => 'https://gateway.test', 'services.mpesa_gateway.secret_key' => 'sk_test_not_a_real_key']);

    $w = chamaWithOfficers(['cycle_started_on' => now()->startOfMonth()->toDateString(), 'contribution_cents' => 100_000], 2);
    ['chama' => $this->chama, 'treasurer' => $this->treasurer, 'chair' => $this->chair, 'members' => [$this->ann, $this->bob]] = $w;
});

it('shows the request page to officials, and nothing to ordinary members', function () {
    $this->actingAs($this->treasurer->user)->get('/mpesa/prompts')->assertOk()->assertSee('Send prompt');
    $this->actingAs($this->chair->user)->get('/mpesa/prompts')->assertOk()->assertDontSee('Send prompt');
    $this->actingAs($this->ann->user)->get('/mpesa/prompts')->assertForbidden();
});

it('says prompts are not set up, and disables the form, without gateway settings', function () {
    config(['services.mpesa_gateway.url' => '', 'services.mpesa_gateway.secret_key' => '']);

    $this->actingAs($this->treasurer->user)->get('/mpesa/prompts')->assertOk()->assertSee('Prompts are not set up')->assertSee('GATEWAY_SECRET_KEY');
});

it('lets only the treasurer send a prompt', function () {
    $body = ['member_id' => $this->ann->id, 'amount' => '1,000'];

    $this->actingAs($this->chair->user)->post('/mpesa/prompts', $body)->assertForbidden();
    $this->actingAs($this->ann->user)->post('/mpesa/prompts', $body)->assertForbidden();
    expect(PaymentRequest::query()->count())->toBe(0);

    $this->actingAs($this->treasurer->user)->post('/mpesa/prompts', $body)->assertRedirect('/mpesa/prompts')->assertSessionHas('status');
    expect(PaymentRequest::query()->count())->toBe(1)->and($this->fake->sent)->toHaveCount(1)->and(Contribution::query()->count())->toBe(0);
});

it('explains problems in plain words and keeps the form values', function () {
    $t = $this->actingAs($this->treasurer->user);

    $t->post('/mpesa/prompts', ['member_id' => $this->ann->id, 'amount' => '10.50'])->assertSessionHas('error');
    $t->post('/mpesa/prompts', ['member_id' => $this->ann->id, 'amount' => 'lots'])->assertSessionHasErrors('amount');
    expect(PaymentRequest::query()->count())->toBe(0);

    $this->fake->failNextRequest = new GatewayException(GatewayException::RATE_LIMITED, 'The gateway is rate limiting requests. Wait a minute and try again.', 30);
    $t->post('/mpesa/prompts', ['member_id' => $this->ann->id, 'amount' => '1000'])->assertRedirect('/mpesa/prompts')->assertSessionHas('error', 'The gateway is rate limiting requests. Wait a minute and try again.');
    expect(PaymentRequest::query()->firstOrFail()->status)->toBe(PaymentRequestStatus::Failed);
});

it('keeps requests inside the member\'s own chama', function () {
    $other = chamaWithOfficers([], 1);
    $this->actingAs($this->treasurer->user)->post('/mpesa/prompts', ['member_id' => $other['members'][0]->id, 'amount' => '1000'])->assertNotFound();
    expect(PaymentRequest::query()->count())->toBe(0);
});

it('checks one request now and posts when the gateway says succeeded', function () {
    $t = $this->actingAs($this->treasurer->user);
    $t->post('/mpesa/prompts', ['member_id' => $this->ann->id, 'amount' => '1000']);
    $pr = PaymentRequest::query()->firstOrFail();

    $t->post("/mpesa/prompts/{$pr->id}/check")->assertSessionHas('status', fn ($s) => str_contains($s, 'Still waiting'));
    expect(Contribution::query()->count())->toBe(0);

    $this->fake->report('pay_fake1', 'succeeded', 'WEB0000001');
    $t->post("/mpesa/prompts/{$pr->id}/check")->assertSessionHas('status', 'Confirmed and posted to the books.');
    $t->post("/mpesa/prompts/{$pr->id}/check");
    expect(Contribution::query()->count())->toBe(1)->and($pr->refresh()->status)->toBe(PaymentRequestStatus::Posted);

    $t->get('/mpesa/prompts')->assertSee('Posted to the books')->assertSee('WEB0000001');
    $this->actingAs($this->chair->user)->post("/mpesa/prompts/{$pr->id}/check")->assertForbidden();
});

it('lists held prompts in the unmatched queue with plain next steps, and lets the treasurer set them aside', function () {
    $t = $this->actingAs($this->treasurer->user);
    $t->post('/mpesa/prompts', ['member_id' => $this->ann->id, 'amount' => '1000']);
    $pr = PaymentRequest::query()->firstOrFail();
    $this->fake->report('pay_fake1', 'needs_review', 'HELD000001', ['late_success']);
    $t->post("/mpesa/prompts/{$pr->id}/check");

    $page = $t->get('/mpesa/unmatched');
    $page->assertOk()->assertSee('Prompts the gateway is holding')->assertSee('HELD000001')->assertSee('after the prompt had already timed out')
        ->assertSee('Nothing has been added to the books')->assertDontSee('All caught up');
    $t->get('/mpesa')->assertSee('Unmatched queue');
    expect(Contribution::query()->count())->toBe(0);

    $t->post("/mpesa/prompts/{$pr->id}/dismiss", [])->assertSessionHasErrors('reason');
    $t->post("/mpesa/prompts/{$pr->id}/dismiss", ['reason' => 'Paid cash at the meeting'])->assertSessionHas('status');
    $t->get('/mpesa/unmatched')->assertSee('All caught up');
    $this->actingAs($this->ann->user)->post("/mpesa/prompts/{$pr->id}/dismiss", ['reason' => 'x'])->assertForbidden();
});

it('checks everything waiting with one button', function () {
    $t = $this->actingAs($this->treasurer->user);
    $t->post('/mpesa/prompts', ['member_id' => $this->ann->id, 'amount' => '1000']);
    $this->fake->report('pay_fake1', 'succeeded', 'ALL0000001');

    $t->post('/mpesa/prompts/check-all')->assertSessionHas('status', 'Checked 1 request(s) with the gateway.');
    expect(Contribution::query()->count())->toBe(1);
});
