// Request a contribution with an M-Pesa prompt. The browser calls the live gateway (the MOCK by default, the
// real Safaricom sandbox only behind an acknowledgement) and the books change only when the gateway says
// `succeeded`. The decision lives in domain/prompts.js, which is tested against the PHP service.
import { store } from '../store.js';
import { format } from '../domain/money.js';
import { normalisePhone } from '../domain/phone.js';
import { periodLabel, periodRange, addMonthsNoOverflow, startOfMonth } from '../domain/dates.js';
import {
  openRequest, applyPayment, dismissRequest, failRequest, ensurePromptState, reasonText, NEXT_STEPS, STATUS_LABEL,
} from '../domain/prompts.js';
import { PROVIDERS, SCENARIOS } from '../gateway/config.js';
import { createGatewayClient, GatewayError, newIdempotencyKey, sendFailure } from '../gateway/client.js';
import { watchPayment } from '../gateway/watch.js';
import { esc, field, errorSlot, memberOptions, options, setFieldError, clearErrors, formError } from './dom.js';
import { readAmount, flash } from './common.js';

const PREF_KEY = 'chama-ledger-demo:gateway:v1';

/** Swappable in tests. */
export const gateways = {
  clients: {},
  for(providerId) {
    const p = PROVIDERS[providerId];
    return (this.clients[providerId] ??= createGatewayClient({ url: p.url, key: p.key }));
  },
};

// What the page remembers between visits: which provider was picked. Never the acknowledgement, never a phone number.
function loadProvider() {
  try {
    const v = JSON.parse(localStorage.getItem(PREF_KEY) ?? 'null');
    if (v && (v.provider === 'mock' || v.provider === 'sandbox')) return v.provider;
  } catch { /* storage unavailable */ }
  return 'mock';
}
let provider = loadProvider();
const saveProvider = () => { try { localStorage.setItem(PREF_KEY, JSON.stringify({ provider })); } catch { /* ignore */ } };

const watchers = new Map(); // request id -> AbortController
const live = new Map(); // request id -> latest status text
let lastLiveId = null;

const kes = (cents) => format(cents);
const memberName = (id) => store.member(id)?.name ?? 'Unknown member';
const timeOf = (ms) => new Date(ms).toLocaleTimeString('en-KE', { hour: '2-digit', minute: '2-digit' });

// ------------------------------------------------------------------ view

function monthOptions() {
  const first = startOfMonth(addMonthsNoOverflow(store.today, -5));
  const list = periodRange(first, store.today).reverse();
  return options([{ value: '', label: 'Oldest unpaid month first' }, ...list.map((p) => ({ value: p, label: `${periodLabel(p)} only` }))], '');
}

function statusCell(r) {
  const bits = [`<strong>${esc(STATUS_LABEL[r.status])}</strong>`];
  if (r.status === 'pending') bits.push('<span class="muted">Not paid yet. Nothing is posted until the gateway says it succeeded.</span>');
  if (r.receipt && (r.status === 'posted' || r.status === 'tested')) bits.push(`<span class="muted">Receipt <span class="mono">${esc(r.receipt)}</span></span>`);
  if (r.note) bits.push(`<span class="muted">${esc(r.note)}</span>`);
  return bits.join('<br>');
}

function requestRows(s) {
  const rows = [...s.paymentRequests].reverse().slice(0, 12);
  if (!rows.length) return '<p class="muted">No requests yet. Send one above.</p>';
  return `<div class="tablewrap"><table class="stack">
    <caption class="sr">M-Pesa prompt requests</caption>
    <thead><tr><th scope="col">Request</th><th scope="col">Member</th><th scope="col" class="num">Amount (KES)</th><th scope="col">Status</th><th scope="col"><span class="sr">Action</span></th></tr></thead>
    <tbody>${rows.map((r) => `<tr data-request="${r.id}">
      <th scope="row" data-label="Request"><span class="mono">${esc(r.reference)}</span><br><span class="muted">${timeOf(r.createdAt)} · ${r.provider === 'sandbox' ? 'Safaricom sandbox' : `mock${r.scenario ? `, ${esc(SCENARIOS.find((x) => x.value === r.scenario)?.label.toLowerCase() ?? r.scenario)}` : ''}`}${r.period ? ` · ${periodLabel(r.period)}` : ''}</span></th>
      <td data-label="Member">${esc(memberName(r.memberId))}</td>
      <td class="num" data-label="Amount">${r.provider === 'sandbox' ? `1 test charge<br><span class="muted">stands in for ${format(r.amountCents, false)}</span>` : format(r.amountCents, false)}</td>
      <td data-label="Status">${statusCell(r)}</td>
      <td class="act">${r.status === 'pending' ? `<button class="quiet small" data-do="check-prompt" data-id="${r.id}" aria-label="Check ${esc(r.reference)} now">Check now</button>` : ''}</td>
    </tr>`).join('')}</tbody></table></div>`;
}

/** Prompts the gateway is holding: shown here and on the M-Pesa import page, next to the unmatched statement payments. */
export function heldHtml() {
  const s = ensurePromptState(store.state);
  const held = s.paymentRequests.filter((r) => r.status === 'review');
  if (!held.length) return '';
  return `<h2 id="held-prompts">Prompts the gateway is holding (${held.length})</h2>
<p class="muted notice">These came from an M-Pesa prompt, not a statement. They are not in the books and are never posted automatically.</p>
${held.map((r) => `<section class="result" aria-labelledby="held-${r.id}">
  <h3 id="held-${r.id}">${kes(r.amountCents)} · ${esc(memberName(r.memberId))}</h3>
  <p><span class="mono">${esc(r.reference)}</span>${r.receipt ? ` · receipt <span class="mono">${esc(r.receipt)}</span>` : ''}</p>
  <p><strong>${esc(reasonText(r.reviewReason))}</strong></p>
  <p>What to do</p>
  <ol>${NEXT_STEPS.map((t) => `<li>${esc(t)}</li>`).join('')}</ol>
  <div class="btnrow"><label class="sr" for="why-${r.id}">Why is ${esc(r.reference)} being set aside?</label><input id="why-${r.id}" type="text" maxlength="160" placeholder="Set aside: say why" style="max-width:20rem"><button class="quiet small" data-do="dismiss-prompt" data-id="${r.id}">Set aside</button></div>
</section>`).join('')}`;
}

function testsHtml(s) {
  if (!s.sandboxTests.length) return '';
  return `<h2>Sandbox test payments (not in the books)</h2>
<p class="muted notice">Each is a KES 1 test charge that stood in for a contribution. None of it is in the chama's books or balances.</p>
<div class="tablewrap"><table class="stack"><caption class="sr">Sandbox test payments</caption>
<thead><tr><th scope="col">Receipt</th><th scope="col">Member it stood in for</th><th scope="col" class="num">Charged (KES)</th><th scope="col" class="num">Stood in for (KES)</th></tr></thead>
<tbody>${s.sandboxTests.map((t) => `<tr><th scope="row" class="mono" data-label="Receipt">${esc(t.receipt)}</th><td data-label="Member">${esc(memberName(t.memberId))}</td><td class="num" data-label="Charged">${t.chargeKes}</td><td class="num" data-label="Stood in for">${format(t.standsInForCents, false)}</td></tr>`).join('')}</tbody></table></div>`;
}

export function view() {
  const s = ensurePromptState(store.state);
  const sandbox = provider === 'sandbox';
  const defaultMember = s.members.find((m) => m.no === 4)?.id ?? 1;
  const liveText = lastLiveId !== null && live.has(lastLiveId) ? live.get(lastLiveId) : '';

  return {
    title: 'Request by M-Pesa',
    html: `
<h1>Request a contribution by M-Pesa</h1>
<p class="lede">Send a prompt to a member's phone. The contribution is posted to the books only when the payments gateway reports the payment as <em>succeeded</em>, and only once. A failed, cancelled or timed-out prompt changes nothing, and a payment the gateway is unsure about waits for a person.</p>

<p class="notice"><strong>Where this goes.</strong> Pressing Send makes your browser call a live payments gateway directly, with a public demo key. It sends the amount, the member's invented phone number and a request reference, nothing else. The default is the <strong>mock gateway</strong>: a simulation of M-Pesa that never contacts Safaricom or a phone, so no money moves. The Laravel app does the same with a secret key kept on its server; a static page cannot keep a secret.</p>

<div class="cols two">
<div>
<form id="prompt-form" data-form="prompt" novalidate>
  ${field('prompt-member', 'Member', `<select id="prompt-member">${memberOptions(s, defaultMember)}</select>`, 'The mock gateway is sent this member\'s phone number from the books.')}
  ${field('prompt-amount', 'Amount (KES)', '<input id="prompt-amount" type="text" inputmode="numeric" autocomplete="off" value="1,000">', 'Whole shillings. The mock accepts up to 1,000 per prompt with the public demo key.')}
  ${field('prompt-period', 'For month', `<select id="prompt-period">${monthOptions()}</select>`)}
  <fieldset class="field"><legend>Gateway</legend><div class="radios">
    <label><input type="radio" name="prompt-provider" value="mock"${sandbox ? '' : ' checked'}> Mock gateway (default)</label>
    <label><input type="radio" name="prompt-provider" value="sandbox"${sandbox ? ' checked' : ''}> Safaricom sandbox (real prompt)</label>
  </div></fieldset>

  <div id="prompt-mock"${sandbox ? ' hidden' : ''}>
    ${field('prompt-scenario', 'What the mock customer does', `<select id="prompt-scenario">${options(SCENARIOS, 'success')}</select>`, 'Choose a failure or an oddity to see that the books stay untouched.')}
  </div>

  <fieldset id="prompt-sandbox" class="field"${sandbox ? '' : ' hidden'}>
    <legend>Safaricom sandbox (opt-in)</legend>
    <p class="msg info" style="border-width:3px"><b>Read this first.</b> This sends a real prompt to the number you enter. Use only your own number. Whether approving it debits a real wallet has not been checked.</p>
    <p>The sandbox accepts at most KES 100 a payment here, so the charge is a flat <strong>KES 1</strong> test charge. KES 1 stands in for the contribution above. A success is recorded as a sandbox test, kept apart from the chama's books and balances.</p>
    ${field('prompt-phone', 'Your own phone number', '<input id="prompt-phone" type="tel" inputmode="tel" autocomplete="off" placeholder="07XX XXX XXX">', 'Not remembered, and not stored. The prompt goes to this number, not to the member\'s.')}
    <div class="field ack"><label for="prompt-ack"><input id="prompt-ack" type="checkbox" data-fresh aria-describedby="prompt-ack-error"><span>I understand this sends a real prompt to the number I entered, that it must be my own number, and that whether approving it debits a real wallet has not been checked.</span></label>
      <p class="field-error" id="prompt-ack-error"></p></div>
  </fieldset>

  ${errorSlot}
  <div class="btnrow"><button type="submit" id="prompt-send">Send prompt</button></div>
</form>
<p id="prompt-live" class="muted" role="status" aria-live="polite">${esc(liveText)}</p>
</div>
<div>
  <h2 style="margin-top:0;border-top:0;padding-top:0">Requests</h2>
  ${requestRows(s)}
  <p class="muted">Each request's reference is <span class="mono">CONTRIB-</span> and its number. A gateway answer is applied once: asking again, or importing a statement with the same receipt, cannot post it twice.</p>
</div>
</div>
${heldHtml()}
${testsHtml(s)}
`,
  };
}

// ------------------------------------------------------------------ live status

function setLive(id, text) {
  live.set(id, text);
  lastLiveId = id;
  const el = document.getElementById('prompt-live');
  if (el) el.textContent = text;
}

const liveNote = (r, tick) => {
  const seconds = Math.round(tick.elapsedMs / 1000);
  const who = `${r.reference}:`;
  if (tick.note === 'paused') return `${who} paused while this page is hidden. It carries on when you come back.`;
  if (tick.note === 'rate_limited' || tick.note === 'unreachable' || tick.note === 'server') return `${who} the gateway did not answer just now. Trying again shortly. Nothing is posted.`;
  if (tick.note === 'timed_out') return `${who} the prompt timed out. Watching a little longer in case a late result turns up; a late result is held for a person, never posted.`;
  if (r.provider === 'sandbox') return `${who} check your phone for an M-Pesa prompt and approve or cancel it (${seconds} s). Not paid yet.`;
  return seconds < 8 ? `${who} the mock customer is answering (${seconds} s). Not paid yet.` : `${who} confirming with the gateway (${seconds} s). Not paid yet; nothing is posted until it says succeeded.`;
};

// ------------------------------------------------------------------ applying a gateway answer

function outcomeMessage(r, out) {
  const who = esc(memberName(r.memberId));
  switch (out.kind) {
    case 'posted': return { text: `Paid. ${kes(r.amountCents)} from ${who} is posted to the books (receipt ${esc(r.receipt)}). The books still balance.`, kind: 'ok' };
    case 'linked': return { text: `Paid. Receipt ${esc(r.receipt)} was already in the books from a statement import, so nothing was posted twice.`, kind: 'ok' };
    case 'tested': return { text: `Sandbox test recorded: a KES 1 charge (receipt ${esc(r.receipt)}) that stood in for ${kes(r.amountCents)} from ${who}. It is not in the chama's books.`, kind: 'ok' };
    case 'review': return { text: `The gateway is holding this payment. ${esc(reasonText(out.reason))} Nothing was posted. See "Prompts the gateway is holding" below.`, kind: 'info' };
    case 'failed': return { text: `${esc(r.note ?? 'The prompt did not go through.')} Nothing was posted.`, kind: 'info' };
    default: return null;
  }
}

async function handlePayment(requestId, payment) {
  ensurePromptState(store.state);
  const before = store.state.paymentRequests.find((x) => x.id === requestId);
  if (!before) return;
  const unchanged = before.gatewayPaymentId === payment.id && before.gatewayStatus === payment.status
    && before.gatewayFlags.join() === payment.flags.join() && before.status === 'pending';
  if (unchanged) return;
  let out;
  const r = await store.run((s) => { out = applyPayment(s, requestId, payment); return out; });
  if (!r.ok) { flash(esc(r.error), 'error'); return; }
  const request = store.state.paymentRequests.find((x) => x.id === requestId);
  const msg = outcomeMessage(request, out);
  if (msg) flash(msg.text, msg.kind);
  if (request.status !== 'pending') setLive(requestId, '');
}

function startWatch(requestId) {
  const request = store.state.paymentRequests.find((x) => x.id === requestId);
  if (!request || !request.gatewayPaymentId || watchers.has(requestId)) return;
  const ctrl = new AbortController();
  watchers.set(requestId, ctrl);
  const p = PROVIDERS[request.provider];
  const client = gateways.for(request.provider);
  setLive(requestId, liveNote(request, { elapsedMs: 0, note: 'pending' }));
  watchPayment({
    fetchPayment: () => client.getPayment(request.gatewayPaymentId),
    onPayment: (payment) => handlePayment(requestId, payment),
    onTick: (tick) => {
      const r = store.state.paymentRequests.find((x) => x.id === requestId);
      if (r) setLive(requestId, liveNote(r, tick));
    },
    backoffMs: p.backoffMs, windowMs: p.windowMs, signal: ctrl.signal,
    isHidden: () => document.hidden,
    whenVisible: () => new Promise((resolve) => document.addEventListener('visibilitychange', resolve, { once: true })),
  }).then((end) => {
    watchers.delete(requestId);
    const r = store.state.paymentRequests.find((x) => x.id === requestId);
    if (end === 'window' && r?.status === 'pending') setLive(requestId, `${r.reference}: still no final answer, so we stopped checking. Press Check now to ask again. Nothing was posted.`);
    else if (r && r.status !== 'pending') setLive(requestId, '');
  }).catch(() => { watchers.delete(requestId); });
}

/** The demo was reset: stop following requests that no longer exist. */
export function resetPrompts() {
  for (const c of watchers.values()) c.abort();
  watchers.clear();
  live.clear();
  lastLiveId = null;
}

/** After a reload: keep following requests that were still waiting. */
export function resume() {
  ensurePromptState(store.state);
  for (const r of store.state.paymentRequests) {
    if (r.status !== 'pending') continue;
    if (r.gatewayPaymentId) startWatch(r.id);
    else adoptByReference(r.id);
  }
}

/** The answer to the prompt request never reached us. Look the payment up by its reference. */
async function adoptByReference(requestId) {
  const r = store.state.paymentRequests.find((x) => x.id === requestId);
  if (!r) return;
  try {
    const found = (await gateways.for(r.provider).listByReference(r.reference))[0];
    if (found) { await handlePayment(requestId, found); startWatch(requestId); return; }
    await store.run((s) => failRequest(s, requestId, 'The gateway has no record of this prompt, so it was never sent.'));
    flash(`${esc(r.reference)}: the gateway has no record of that prompt, so it was never sent. Nothing was posted.`, 'info');
  } catch { /* unreachable: leave it pending; Check now asks again */ }
}

// ------------------------------------------------------------------ the form

const sandboxAllowed = (form) => {
  const phone = form.querySelector('#prompt-phone').value;
  const ack = form.querySelector('#prompt-ack').checked;
  let ok = true;
  clearAckError(form);
  if (normalisePhone(phone) === null) { setFieldError(form, 'prompt-phone', 'Enter your own Kenyan mobile number, for example 0712 345 678.'); ok = false; }
  if (!ack) { form.querySelector('#prompt-ack-error').textContent = 'Tick the box to confirm before a real prompt is sent.'; form.querySelector('#prompt-ack').setAttribute('aria-invalid', 'true'); ok = false; }
  return ok;
};
const clearAckError = (form) => { form.querySelector('#prompt-ack-error').textContent = ''; form.querySelector('#prompt-ack').removeAttribute('aria-invalid'); };

export const forms = {
  async prompt(form) {
    clearErrors(form);
    clearAckError(form);
    const cents = readAmount(form, 'prompt-amount');
    if (cents === null) return;
    const memberId = Number(form.querySelector('#prompt-member').value);
    const periodValue = form.querySelector('#prompt-period').value || null;
    const chosen = form.querySelector('input[name="prompt-provider"]:checked').value;
    const p = PROVIDERS[chosen];
    const member = store.member(memberId);

    if (chosen === 'mock' && cents / 100 > p.capKes) { setFieldError(form, 'prompt-amount', `The public demo key sends at most KES ${p.capKes.toLocaleString('en-KE')} per prompt. Enter ${p.capKes.toLocaleString('en-KE')} or less.`); return; }
    if (chosen === 'sandbox') {
      if (!sandboxAllowed(form)) { (form.querySelector('[aria-invalid="true"]'))?.focus(); return; }
    }
    const typedPhone = chosen === 'sandbox' ? normalisePhone(form.querySelector('#prompt-phone').value) : null;
    const scenario = chosen === 'mock' ? form.querySelector('#prompt-scenario').value : null;
    const idempotencyKey = newIdempotencyKey();

    let request;
    const opened = await store.run((s) => { request = openRequest(s, member, cents, periodValue, { provider: chosen, scenario, idempotencyKey }); return request; });
    if (!opened.ok) { formError(form, opened.error); return; }
    // The acknowledgement and the phone number are for this one send. Clear them now.
    if (chosen === 'sandbox') { document.getElementById('prompt-phone').value = ''; document.getElementById('prompt-ack').checked = false; }

    const input = {
      amount: request.chargeKes,
      phone: chosen === 'sandbox' ? typedPhone : member.phone,
      reference: request.reference,
      description: 'Chama contribution',
      ...(chosen === 'mock' ? { scenario } : {}),
    };
    flash(chosen === 'sandbox'
      ? `Sending a real KES 1 test prompt to the number you entered for ${esc(request.reference)}…`
      : `Sending a prompt to the mock gateway for ${esc(request.reference)}…`, 'info');
    try {
      const { payment } = await gateways.for(chosen).createPayment(input, idempotencyKey);
      await handlePayment(request.id, payment);
      if (store.state.paymentRequests.find((x) => x.id === request.id)?.status === 'pending') {
        flash(chosen === 'sandbox'
          ? `Prompt sent for ${esc(request.reference)}. Check your phone. It is posted nowhere: a success is only recorded as a sandbox test.`
          : `Prompt sent for ${esc(request.reference)}. It is posted to the books only when the gateway confirms it.`, 'info');
        startWatch(request.id);
      }
    } catch (e) {
      if (!(e instanceof GatewayError)) throw e;
      if (e.nothingWasCreated) {
        await store.run((s) => failRequest(s, request.id, sendFailure(e, chosen), { definitelyNotSent: true }));
        flash(`${esc(sendFailure(e, chosen))} Nothing was posted.`, 'error');
      } else {
        await store.run((s) => failRequest(s, request.id, 'The gateway did not answer. Looking it up by its reference.', { definitelyNotSent: false }));
        flash(`${esc(sendFailure(e, chosen))} Looking for it by reference; nothing is posted unless it succeeded.`, 'info');
        adoptByReference(request.id);
      }
    }
  },
};

export const changes = {
  prompt(form, event) {
    if (event.target.name !== 'prompt-provider') return;
    provider = event.target.value === 'sandbox' ? 'sandbox' : 'mock';
    saveProvider();
    form.querySelector('#prompt-mock').hidden = provider === 'sandbox';
    form.querySelector('#prompt-sandbox').hidden = provider !== 'sandbox';
    form.querySelector('#prompt-ack').checked = false;
  },
};

export const dismissClick = async (el) => {
  const id = Number(el.dataset.id);
  const input = document.getElementById(`why-${id}`);
  const reason = input?.value.trim() ?? '';
  if (!reason) { flash('Say why you are setting this aside.', 'error'); input?.focus(); return; }
  const r = await store.run((s) => dismissRequest(s, id, reason));
  if (r.ok) flash('Set aside. Nothing was added to the books.');
  else flash(esc(r.error), 'error');
};

export const clicks = {
  async 'check-prompt'(el) {
    const id = Number(el.dataset.id);
    const r = store.state.paymentRequests.find((x) => x.id === id);
    if (!r || r.status !== 'pending') return;
    el.disabled = true;
    try {
      if (!r.gatewayPaymentId) { await adoptByReference(id); return; }
      const payment = await gateways.for(r.provider).getPayment(r.gatewayPaymentId);
      await handlePayment(id, payment);
      const now = store.state.paymentRequests.find((x) => x.id === id);
      if (now.status === 'pending') { flash(`${esc(r.reference)} is still waiting for M-Pesa. Nothing is posted until the gateway says it succeeded.`, 'info'); startWatch(id); }
    } catch (e) {
      if (!(e instanceof GatewayError)) throw e;
      flash(`Could not check ${esc(r.reference)} just now: ${esc(e.message)} Nothing was posted.`, 'error');
    } finally { el.disabled = false; }
  },
  'dismiss-prompt': dismissClick,
};


