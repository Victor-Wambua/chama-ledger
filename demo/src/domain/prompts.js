// Port of App\Mpesa\PaymentRequestService: collect a contribution with an M-Pesa prompt and book it
// only when the gateway says it succeeded. The wording of the "held" reasons is copied from
// App\Mpesa\PromptReasons, and tests/Feature/DemoParityTest.php runs the PHP side of the same steps.
//
// The browser demo adds one thing the PHP app does not have: a SANDBOX request. It asks the real
// Safaricom sandbox for a flat KES 1 test charge. A success there is recorded as a test, in
// state.sandboxTests, and never touches the chama's books.
import { LedgerError } from './errors.js';
import { recordContribution } from './contributions.js';
import { resolvePayment } from './mpesa.js';
import { normalisePhone } from './phone.js';

export const MAX_KES = 150_000;

/** Gateway flags that mean "do not post this", most telling first. */
export const REVIEW_FLAGS = ['late_success', 'callback_query_mismatch', 'callback_field_mismatch', 'unverified_success', 'push_outcome_unknown'];

export const REASON_TEXT = {
  late_success: 'A success result reached the gateway after the prompt had already timed out, so the gateway is holding it instead of marking it paid.',
  callback_query_mismatch: "M-Pesa's callback said the payment succeeded but the gateway's own status check disagreed, so the gateway is holding it.",
  callback_field_mismatch: 'The success callback did not match what was asked for (amount or phone), so the gateway is holding it.',
  unverified_success: 'A success result could not be verified, so the gateway is holding it.',
  push_outcome_unknown: 'The gateway never learned whether the prompt was sent, so it is holding the payment.',
  amount_mismatch: 'The gateway reports a different amount from the one requested.',
  reference_mismatch: "The gateway's payment carries a different reference from this request.",
  no_receipt: 'The gateway reports success but gave no usable M-Pesa receipt number, so there is nothing to record the payment against.',
  receipt_conflict: 'This M-Pesa receipt is already in the books for a different member or amount, or was set aside.',
  needs_review: 'The gateway marked this payment for review.',
};

export const NEXT_STEPS = [
  'Nothing has been added to the books for this payment.',
  'Look for the receipt on your paybill or till statement, or ask the member for their M-Pesa message.',
  'If the money is there, import the statement. The existing import books it once, by phone number or a reference like CHAMA-012.',
  'If it is not there, or you settled it another way, set this aside and say why.',
];

export const reasonText = (code) => REASON_TEXT[code] ?? REASON_TEXT.needs_review;
export const reasonFromFlags = (flags) => REVIEW_FLAGS.find((f) => flags.includes(f)) ?? 'needs_review';

/** The Africa/Nairobi wall clock (UTC+3, no daylight saving) for an ISO instant, as "YYYY-MM-DD HH:MM:SS". */
export function nairobiTime(iso) {
  const ms = Date.parse(iso);
  const t = new Date((Number.isNaN(ms) ? Date.now() : ms) + 3 * 3_600_000);
  const p = (n) => String(n).padStart(2, '0');
  return `${t.getUTCFullYear()}-${p(t.getUTCMonth() + 1)}-${p(t.getUTCDate())} ${p(t.getUTCHours())}:${p(t.getUTCMinutes())}:${p(t.getUTCSeconds())}`;
}

/** Saved states from before prompts existed get the new lists. */
export function ensurePromptState(state) {
  state.paymentRequests ??= [];
  state.sandboxTests ??= [];
  state.seq.paymentRequest ??= 1;
  return state;
}

/**
 * Record a request. Nothing is sent and nothing is posted. `provider` is 'mock' or 'sandbox'; a
 * sandbox request is for a flat KES 1 whatever the contribution amount is.
 */
export function openRequest(state, member, amountCents, period = null, { provider = 'mock', scenario = null, idempotencyKey = null, now = Date.now() } = {}) {
  ensurePromptState(state);
  if (!member.active) throw new LedgerError('Choose an active member of this chama.');
  if (!(amountCents > 0) || amountCents % 100 !== 0) throw new LedgerError('An M-Pesa prompt is for whole shillings, for example 1500.');
  if (amountCents > MAX_KES * 100) throw new LedgerError('A prompt can be for at most KES 150,000.');
  if (period !== null && !/^\d{4}-(0[1-9]|1[0-2])$/.test(period)) throw new LedgerError('Choose a month like 2026-03, or leave it blank to clear the oldest unpaid month first.');
  if (provider === 'mock' && normalisePhone(member.phone) === null) throw new LedgerError(`${member.name} has no valid M-Pesa phone number on file.`);

  const id = state.seq.paymentRequest++;
  const request = {
    id, memberId: member.id, amountCents, period, provider, scenario,
    chargeKes: provider === 'sandbox' ? 1 : amountCents / 100,
    reference: `CONTRIB-${id}`, idempotencyKey,
    status: 'pending', note: null, reviewReason: null,
    gatewayPaymentId: null, gatewayStatus: null, gatewayFlags: [], receipt: null, resultDesc: null, phoneMasked: null,
    mpesaTxId: null, entryId: null, postedAt: null, createdAt: now, updatedAt: now,
  };
  state.paymentRequests.push(request);
  return request;
}

/**
 * Apply a gateway payment to a request. The whole of "when may money be booked".
 * Returns { kind, reason, splits }:
 *   posted, linked, duplicate, pending, failed, review, held, tested (sandbox only: recorded as a test).
 */
export function applyPayment(state, requestId, payment, now = Date.now()) {
  ensurePromptState(state);
  const r = state.paymentRequests.find((x) => x.id === requestId);
  if (r.gatewayPaymentId !== null && r.gatewayPaymentId !== payment.id) throw new LedgerError('That gateway payment belongs to a different request.');
  if (state.paymentRequests.some((x) => x.gatewayPaymentId === payment.id && x.id !== r.id)) throw new LedgerError('That gateway payment is already attached to another request.');

  if (r.status === 'posted' || r.status === 'tested') return { kind: 'duplicate', reason: null, splits: [] };
  const lateWatch = r.status === 'failed' && r.gatewayStatus === 'timed_out';
  if (r.status !== 'pending' && !(lateWatch && payment.status === 'needs_review')) return { kind: 'held', reason: null, splits: [] };

  Object.assign(r, {
    gatewayPaymentId: payment.id, gatewayStatus: payment.status, gatewayFlags: [...(payment.flags ?? [])],
    receipt: payment.receipt ?? null, resultDesc: payment.resultDesc ? String(payment.resultDesc).slice(0, 250) : null,
    phoneMasked: payment.phoneMasked ?? r.phoneMasked, updatedAt: now,
  });

  switch (payment.status) {
    case 'succeeded': return settle(state, r, payment, now);
    case 'needs_review': return hold(r, reasonFromFlags(payment.flags ?? []));
    case 'failed': case 'cancelled': case 'timed_out': return fail(r, payment);
    default: return { kind: 'pending', reason: null, splits: [] };
  }
}

function fail(r, payment) {
  r.status = 'failed';
  r.note = payment.status === 'cancelled' ? 'The member cancelled the prompt.'
    : payment.status === 'timed_out' ? 'No answer came before the deadline. If a late confirmation turns up it is held for a person, never posted automatically.'
      : `M-Pesa reported that the payment did not go through${payment.resultDesc ? `: ${payment.resultDesc}` : '.'}`;
  return { kind: 'failed', reason: null, splits: [] };
}

function hold(r, reason) {
  Object.assign(r, { status: 'review', reviewReason: reason, note: null });
  return { kind: 'review', reason, splits: [] };
}

function settle(state, r, payment, now) {
  const flag = REVIEW_FLAGS.find((f) => (payment.flags ?? []).includes(f));
  if (flag) return hold(r, flag);
  if (payment.reference !== r.reference) return hold(r, 'reference_mismatch');
  if (payment.amountKes !== r.chargeKes) return hold(r, 'amount_mismatch');
  const receipt = String(payment.receipt ?? '').trim().toUpperCase();
  if (!/^[A-Z0-9]{6,20}$/.test(receipt)) return hold(r, 'no_receipt');
  const member = state.members.find((m) => m.id === r.memberId);

  if (r.provider === 'sandbox') return recordTest(state, r, payment, receipt, member, now);

  const existing = state.mpesaTx.find((t) => t.receipt === receipt);
  if (existing) return meet(state, r, existing, member, now);

  const paidAt = nairobiTime(payment.updatedAt);
  const rows = recordContribution(state, member, r.amountCents, paidAt, { method: 'mpesa', reference: receipt, period: r.period });
  const tx = {
    id: state.seq.mpesa++, importId: null, receipt, paidAt, amountCents: r.amountCents,
    phone: payment.phoneMasked ?? null, accountRef: r.reference, payerName: member.name,
    status: 'matched', matchMethod: 'gateway', memberId: member.id, note: null, receiptEntryId: rows[0].entryId,
  };
  state.mpesaTx.push(tx);
  for (const row of rows) row.mpesaTxId = tx.id;
  Object.assign(r, { status: 'posted', note: null, reviewReason: null, mpesaTxId: tx.id, entryId: rows[0].entryId, postedAt: now });
  return { kind: 'posted', reason: null, splits: rows.map((x) => [x.period, x.amountCents]) };
}

/** The receipt is already in the books (a statement import got there first). Never book it again. */
function meet(state, r, tx, member, now) {
  const sameAmount = tx.amountCents === r.amountCents;
  if (tx.status === 'matched' && tx.memberId === member.id && sameAmount) {
    Object.assign(r, { status: 'posted', note: 'This receipt was already in the books from a statement import.', reviewReason: null, mpesaTxId: tx.id, entryId: tx.receiptEntryId, postedAt: now });
    return { kind: 'linked', reason: null, splits: [] };
  }
  if (tx.status === 'unmatched' && sameAmount) {
    resolvePayment(state, tx.id, member);
    Object.assign(r, { status: 'posted', note: 'This receipt was waiting in the unmatched list from a statement import. It now belongs to this member.', reviewReason: null, mpesaTxId: tx.id, entryId: tx.receiptEntryId, postedAt: now });
    return { kind: 'posted', reason: null, splits: state.contributions.filter((c) => c.mpesaTxId === tx.id).map((c) => [c.period, c.amountCents]) };
  }
  return hold(r, 'receipt_conflict');
}

/** Sandbox success: a KES 1 test charge. Recorded once per receipt, kept out of the books. */
function recordTest(state, r, payment, receipt, member, now) {
  if (!state.sandboxTests.some((t) => t.receipt === receipt)) {
    state.sandboxTests.push({
      id: state.sandboxTests.length + 1, requestId: r.id, paymentId: payment.id, receipt, memberId: member.id,
      chargeKes: r.chargeKes, standsInForCents: r.amountCents, at: now,
    });
  }
  Object.assign(r, { status: 'tested', note: null, reviewReason: null, postedAt: now });
  return { kind: 'tested', reason: null, splits: [] };
}

/** A person sets a review item aside. The books stay as they are. */
export function dismissRequest(state, requestId, reason) {
  ensurePromptState(state);
  const r = state.paymentRequests.find((x) => x.id === requestId);
  if (r.status !== 'review') throw new LedgerError('Only a payment that is waiting for a person can be set aside.');
  Object.assign(r, { status: 'dismissed', note: reason });
  return r;
}

/** Record that the gateway refused the request, or that it never answered. */
export function failRequest(state, requestId, note, { definitelyNotSent = true } = {}) {
  const r = state.paymentRequests.find((x) => x.id === requestId);
  if (r.status !== 'pending') return r;
  r.note = note;
  if (definitelyNotSent) r.status = 'failed';
  return r;
}

export const STATUS_LABEL = {
  pending: 'Waiting for M-Pesa', posted: 'Posted to the books', tested: 'Sandbox test, not in the books',
  failed: 'Did not go through', review: 'Needs a person', dismissed: 'Set aside',
};
