// The browser side of the M-Pesa prompt flow, with every network call stubbed. Nothing here reaches a gateway.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createGatewayClient, GatewayError, parseRetryAfter, sendFailure, toPayment } from '../src/gateway/client.js';
import { watchPayment } from '../src/gateway/watch.js';
import { LATE_WATCH_MS, MOCK, SANDBOX } from '../src/gateway/config.js';
import { buildSeed } from '../src/seed.js';
import { createState, freezeEntries } from '../src/domain/state.js';
import { trialBalance } from '../src/domain/ledger.js';
import { openRequest, applyPayment, nairobiTime, ensurePromptState, reasonFromFlags } from '../src/domain/prompts.js';
import { LedgerError } from '../src/domain/errors.js';

const rawPayment = (over = {}) => ({
  id: 'pay_abc', reference: 'CONTRIB-1', amount: 1000, currency: 'KES', phone_masked: '2547****001', status: 'pending',
  created_at: '2026-11-28T10:00:00.000Z', updated_at: '2026-11-28T10:00:00.000Z', expires_at: '2026-11-28T10:01:30.000Z', flags: [], ...over,
});
const reply = (status, body, headers = {}) => async () => ({ ok: status >= 200 && status < 300, status, headers: { get: (h) => headers[h] ?? null }, json: async () => body });

test('the client sends the public key, an idempotency key and only the documented fields', async () => {
  const calls = [];
  const client = createGatewayClient({ ...MOCK, fetch: async (url, init) => { calls.push({ url, init }); return reply(202, { data: rawPayment() })(); } });
  const { payment, replayed } = await client.createPayment({ amount: 1000, phone: '+254700000004', reference: 'CONTRIB-1', description: 'Chama contribution', scenario: 'success' }, 'chama-key-12345678');
  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, `${MOCK.url}/v1/payments`);
  assert.equal(calls[0].init.method, 'POST');
  assert.equal(calls[0].init.headers.Authorization, `Bearer ${MOCK.key}`);
  assert.equal(calls[0].init.headers['Idempotency-Key'], 'chama-key-12345678');
  assert.deepEqual(JSON.parse(calls[0].init.body), { amount: 1000, phone: '+254700000004', reference: 'CONTRIB-1', description: 'Chama contribution', scenario: 'success' });
  assert.equal(replayed, false);
  assert.equal(payment.amountKes, 1000);
  assert.equal(payment.phoneMasked, '2547****001');
});

test('the sandbox request carries no scenario and goes to the sandbox host', async () => {
  const calls = [];
  const client = createGatewayClient({ ...SANDBOX, fetch: async (url, init) => { calls.push({ url, init }); return reply(202, { data: rawPayment({ amount: 1 }) })(); } });
  await client.createPayment({ amount: 1, phone: '+254712345678', reference: 'CONTRIB-2', description: 'Chama contribution' }, 'chama-key-12345678');
  assert.equal(calls[0].url, `${SANDBOX.url}/v1/payments`);
  assert.ok(!('scenario' in JSON.parse(calls[0].init.body)));
});

test('a repeat of the same request is reported as replayed', async () => {
  const client = createGatewayClient({ ...MOCK, fetch: reply(200, { data: rawPayment() }) });
  assert.equal((await client.createPayment({ amount: 1000, phone: '+254700000004', reference: 'CONTRIB-1' }, 'chama-key-12345678')).replayed, true);
});

test('gateway failures become plain error kinds, and only some mean nothing was created', async () => {
  const kinds = [
    [429, { error: { code: 'rate_limited', message: 'x' } }, { 'Retry-After': '12' }, 'rate_limited', true],
    [422, { error: { code: 'amount_exceeds_key_cap', message: 'x' } }, {}, 'over_cap', true],
    [422, { error: { code: 'validation_error', message: 'phone must be a Kenyan mobile number', field: 'phone' } }, {}, 'validation', true],
    [401, { error: { code: 'unauthorized', message: 'x' } }, {}, 'unauthorized', true],
    [403, { error: { code: 'phone_not_approved', message: 'x' } }, {}, 'phone_not_approved', false],
    [409, { error: { code: 'reference_pending', message: 'x' } }, {}, 'reference_pending', false],
    [500, { error: { code: 'internal_error', message: 'x' } }, {}, 'server', false],
  ];
  for (const [status, body, headers, kind, nothing] of kinds) {
    const client = createGatewayClient({ ...MOCK, fetch: reply(status, body, headers) });
    await assert.rejects(client.createPayment({ amount: 1, phone: '1', reference: 'r' }, 'k'), (e) => e instanceof GatewayError && e.kind === kind && e.nothingWasCreated === nothing, kind);
  }
  const down = createGatewayClient({ ...MOCK, fetch: async () => { throw new TypeError('network'); } });
  await assert.rejects(down.getPayment('pay_abc'), (e) => e.kind === 'unreachable' && e.nothingWasCreated === false);
});

test('Retry-After is read as seconds or a date and clamped', () => {
  assert.equal(parseRetryAfter('12'), 12);
  assert.equal(parseRetryAfter('0'), 1);
  assert.equal(parseRetryAfter('99999'), 600);
  assert.equal(parseRetryAfter('Sat, 28 Nov 2026 10:00:30 GMT', Date.parse('2026-11-28T10:00:00Z')), 30);
  assert.equal(parseRetryAfter(null), null);
  assert.equal(parseRetryAfter('soon'), null);
});

test('failure copy says nothing was posted or sent, and never claims money moved', () => {
  for (const kind of ['rate_limited', 'over_cap', 'phone_not_approved', 'validation', 'unreachable', 'server']) {
    for (const where of ['mock', 'sandbox']) {
      const text = sendFailure(new GatewayError(kind, 'm', { retryAfterSec: 20 }), where);
      assert.match(text, /no prompt|No prompt/i, `${where} ${kind}`);
      assert.doesNotMatch(text, /charged|paid/i);
    }
  }
});

test('toPayment reads the gateway shape, tolerating missing fields', () => {
  const p = toPayment(rawPayment({ status: 'succeeded', mpesa_receipt: 'MOCKD9FD31', result_code: 0, flags: ['settled_by_query', 7] }));
  assert.deepEqual([p.status, p.receipt, p.resultCode, p.flags], ['succeeded', 'MOCKD9FD31', 0, ['settled_by_query']]);
  assert.equal(toPayment({}).receipt, null);
});

// ---------------------------------------------------------------- watching

function clock() {
  let t = 1_000_000;
  const sleeps = [];
  return { now: () => t, sleep: async (ms) => { sleeps.push(ms); t += ms; }, sleeps, advance: (ms) => { t += ms; } };
}
const sequence = (...answers) => { let i = 0; return async () => { const a = answers[Math.min(i++, answers.length - 1)]; if (a instanceof Error) throw a; return toPayment(a); }; };

test('polling backs off, calls back with every answer and stops at a final state', async () => {
  const c = clock();
  const seen = [];
  const end = await watchPayment({
    fetchPayment: sequence(rawPayment(), rawPayment(), rawPayment(), rawPayment({ status: 'succeeded', mpesa_receipt: 'MOCKD9FD31' })),
    onPayment: (p) => seen.push(p.status), backoffMs: [1500, 1500, 2000, 3000], windowMs: 150_000, sleep: c.sleep, now: c.now,
  });
  assert.equal(end, 'final');
  assert.deepEqual(seen, ['pending', 'pending', 'pending', 'succeeded']);
  assert.deepEqual(c.sleeps, [1500, 1500, 2000]);
});

test('every final state stops polling', async () => {
  for (const status of ['succeeded', 'failed', 'cancelled', 'needs_review']) {
    const c = clock();
    let n = 0;
    const end = await watchPayment({ fetchPayment: async () => { n++; return toPayment(rawPayment({ status })); }, onPayment: () => {}, backoffMs: [1500], windowMs: 150_000, sleep: c.sleep, now: c.now });
    assert.equal(end, 'final');
    assert.equal(n, 1, status);
  }
});

test('it pauses while the page is hidden and carries on when it is visible again', async () => {
  const c = clock();
  let hidden = true;
  let resumed = 0;
  let n = 0;
  const end = await watchPayment({
    fetchPayment: async () => { n++; return toPayment(rawPayment({ status: 'succeeded' })); },
    onPayment: () => {}, backoffMs: [1500], windowMs: 150_000, sleep: c.sleep, now: c.now,
    isHidden: () => hidden, whenVisible: async () => { resumed++; hidden = false; },
  });
  assert.equal(end, 'final');
  assert.equal(resumed, 1);
  assert.equal(n, 1);
});

test('a rate limit is waited out for at least its Retry-After', async () => {
  const c = clock();
  const end = await watchPayment({
    fetchPayment: sequence(new GatewayError('rate_limited', 'slow', { retryAfterSec: 30 }), rawPayment({ status: 'succeeded' })),
    onPayment: () => {}, backoffMs: [1500], windowMs: 150_000, sleep: c.sleep, now: c.now,
  });
  assert.equal(end, 'final');
  assert.deepEqual(c.sleeps, [30_000]);
});

test('it gives up when the window ends, leaving the request pending', async () => {
  const c = clock();
  const end = await watchPayment({ fetchPayment: sequence(rawPayment()), onPayment: () => {}, backoffMs: [5000], windowMs: 20_000, sleep: c.sleep, now: c.now });
  assert.equal(end, 'window');
});

test('a timeout is watched a little longer for a late result', async () => {
  const c = clock();
  const seen = [];
  const end = await watchPayment({
    fetchPayment: sequence(rawPayment({ status: 'timed_out' }), rawPayment({ status: 'timed_out' }), rawPayment({ status: 'needs_review', flags: ['late_success'] })),
    onPayment: (p) => seen.push(p.status), backoffMs: [5000], windowMs: 150_000, sleep: c.sleep, now: c.now,
  });
  assert.equal(end, 'final');
  assert.deepEqual(seen, ['timed_out', 'timed_out', 'needs_review']);

  const c2 = clock();
  let n = 0;
  const end2 = await watchPayment({ fetchPayment: async () => { n++; return toPayment(rawPayment({ status: 'timed_out' })); }, onPayment: () => {}, backoffMs: [10_000], windowMs: 150_000, sleep: c2.sleep, now: c2.now });
  assert.equal(end2, 'final');
  assert.ok(n * 10_000 >= LATE_WATCH_MS && n <= 5, `stopped after ${n} polls`);
});

test('an abort stops it', async () => {
  const ctrl = new AbortController();
  ctrl.abort();
  assert.equal(await watchPayment({ fetchPayment: sequence(rawPayment()), onPayment: () => {}, backoffMs: [1500], windowMs: 1000, signal: ctrl.signal }), 'aborted');
});

// ---------------------------------------------------------------- booking rule, browser side

const payment = (r, over = {}) => ({ id: 'pay_x1', reference: r.reference, amountKes: r.chargeKes, status: 'succeeded', receipt: 'MOCKD9FD31', phoneMasked: '2547****004', flags: [], updatedAt: '2026-11-28T10:00:03.000Z', ...over });

test('a mock success posts the contribution once; polling again or importing the same receipt changes nothing', async () => {
  const s = await buildSeed('2026-11-27');
  const member = s.members.find((m) => m.no === 4);
  const r = openRequest(s, member, 100_000, null, { scenario: 'success' });
  assert.equal(r.reference, 'CONTRIB-1');
  const entriesBefore = s.entries.length;
  assert.equal(applyPayment(s, r.id, payment(r, { status: 'pending' })).kind, 'pending');
  assert.equal(s.entries.length, entriesBefore);
  assert.equal(applyPayment(s, r.id, payment(r)).kind, 'posted');
  assert.equal(s.entries.length, entriesBefore + 1);
  for (let i = 0; i < 3; i++) assert.equal(applyPayment(s, r.id, payment(r)).kind, 'duplicate');
  assert.equal(s.entries.length, entriesBefore + 1);
  assert.equal(trialBalance(s).isBalanced, true);
  assert.equal(s.mpesaTx.filter((t) => t.receipt === 'MOCKD9FD31').length, 1);
});

test('failed, cancelled, timed out and held prompts leave the books alone', async () => {
  const s = await buildSeed('2026-11-27');
  const member = s.members.find((m) => m.no === 4);
  const before = JSON.stringify([s.entries, s.contributions, s.mpesaTx]);
  const cases = [['failed', []], ['cancelled', []], ['timed_out', []], ['needs_review', ['late_success']], ['needs_review', ['callback_query_mismatch']]];
  for (const [status, flags] of cases) {
    const r = openRequest(s, member, 100_000);
    applyPayment(s, r.id, payment(r, { id: `pay_${s.seq.paymentRequest}`, status, flags }));
  }
  assert.equal(JSON.stringify([s.entries, s.contributions, s.mpesaTx]), before);
  assert.deepEqual(s.paymentRequests.map((r) => r.status), ['failed', 'failed', 'failed', 'review', 'review']);
});

test('a sandbox success is a KES 1 test: recorded once per receipt, never in the books', async () => {
  const s = await buildSeed('2026-11-27');
  const member = s.members.find((m) => m.no === 4);
  const before = JSON.stringify([s.entries, s.contributions, s.mpesaTx]);
  const r = openRequest(s, member, 150_000, null, { provider: 'sandbox' });
  assert.equal(r.chargeKes, 1);
  assert.equal(applyPayment(s, r.id, payment(r, { id: 'pay_sbx1', receipt: 'UKSI33RRGY' })).kind, 'tested');
  assert.equal(applyPayment(s, r.id, payment(r, { id: 'pay_sbx1', receipt: 'UKSI33RRGY' })).kind, 'duplicate');
  const again = openRequest(s, member, 150_000, null, { provider: 'sandbox' });
  applyPayment(s, again.id, payment(again, { id: 'pay_sbx2', receipt: 'UKSI33RRGY' }));
  assert.equal(s.sandboxTests.length, 1);
  assert.equal(JSON.stringify([s.entries, s.contributions, s.mpesaTx]), before);
  assert.equal(r.status, 'tested');
});

test('a sandbox payment for the wrong amount, or a held one, is not recorded as a test', async () => {
  const s = await buildSeed('2026-11-27');
  const member = s.members.find((m) => m.no === 4);
  const r = openRequest(s, member, 150_000, null, { provider: 'sandbox' });
  assert.equal(applyPayment(s, r.id, payment(r, { amountKes: 100 })).reason, 'amount_mismatch');
  const h = openRequest(s, member, 150_000, null, { provider: 'sandbox' });
  assert.equal(applyPayment(s, h.id, payment(h, { id: 'pay_sbx9', status: 'needs_review', flags: ['late_success'] })).reason, 'late_success');
  assert.equal(s.sandboxTests.length, 0);
});

test('a sandbox request needs no phone on the member, but a mock one does', async () => {
  const s = await buildSeed('2026-11-27');
  const member = { ...s.members.find((m) => m.no === 4), phone: null };
  assert.doesNotThrow(() => openRequest(s, member, 100_000, null, { provider: 'sandbox' }));
  assert.throws(() => openRequest(s, member, 100_000), (e) => e instanceof LedgerError && /no valid M-Pesa phone/.test(e.message));
});

test('Nairobi time is UTC+3 and crosses the date line', () => {
  assert.equal(nairobiTime('2026-03-10T09:00:20.000Z'), '2026-03-10 12:00:20');
  assert.equal(nairobiTime('2026-03-10T22:30:00.000Z'), '2026-03-11 01:30:00');
});

test('a saved book from before prompts existed gets empty prompt lists', () => {
  const old = freezeEntries(createState({}, []));
  delete old.paymentRequests; delete old.sandboxTests; delete old.seq.paymentRequest;
  ensurePromptState(old);
  assert.deepEqual([old.paymentRequests, old.sandboxTests, old.seq.paymentRequest], [[], [], 1]);
});

test('held reasons come from flags in priority order', () => {
  assert.equal(reasonFromFlags(['callback_query_mismatch', 'late_success']), 'late_success');
  assert.equal(reasonFromFlags(['settled_by_query']), 'needs_review');
});
