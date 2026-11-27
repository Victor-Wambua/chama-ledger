import { store } from '../store.js';
import { ACCOUNTS, accountName, post, debit, credit, verify, trialBalance } from '../domain/ledger.js';
import { voidContribution } from '../domain/contributions.js';
import { parseMoney, format } from '../domain/money.js';
import { InvalidInput } from '../domain/errors.js';
import { dateLabel } from '../domain/dates.js';
import { esc, num, field, errorSlot, options, setFieldError } from './dom.js';
import { submitAction, buttonAction } from './common.js';

let checkResult = null;
let filter = '';

function checkHtml() {
  if (checkResult === null) return '';
  return checkResult.length ? `<b>Problems found.</b> ${esc(checkResult.join(' '))}` : `<b>Checked ${store.state.entries.length} entries.</b> Every entry balances and the trial balance nets to zero.`;
}

export function view() {
  const s = store.state;
  const tb = trialBalance(s);
  const reversedIds = new Set(s.entries.filter((e) => e.reversesEntryId !== null).map((e) => e.reversesEntryId));
  const contribByEntry = new Map();
  for (const c of s.contributions) if (!c.voidedAt) contribByEntry.set(c.entryId, c.id);
  const entries = [...s.entries].reverse().filter((e) => !filter || e.lines.some((l) => l.account === filter)).slice(0, 25);
  const acctOptions = ACCOUNTS.map((a) => ({ value: a.code, label: `${a.code} ${a.name}` }));

  return {
    title: 'Books',
    html: `
<h1>Books</h1>
<p class="lede">The ledger is the money. Every business action ends in one balanced journal entry; savings, loan balances and the cash position are all read from it.</p>

<h2 style="margin-top:1.5rem">Trial balance</h2>
<div class="tablewrap"><table>
  <caption class="sr">Trial balance</caption>
  <thead><tr><th scope="col">Code</th><th scope="col">Account</th><th scope="col" class="num">Debit (KES)</th><th scope="col" class="num">Credit (KES)</th></tr></thead>
  <tbody>${tb.rows.map((r) => `<tr><td class="mono">${r.code}</td><th scope="row">${esc(r.name)}</th><td class="num">${r.debit ? num(r.debit) : ''}</td><td class="num">${r.credit ? num(r.credit) : ''}</td></tr>`).join('')}</tbody>
  <tfoot><tr><td></td><th scope="row">Total</th><td class="num">${num(tb.totalDebits)}</td><td class="num">${num(tb.totalCredits)}</td></tr></tfoot>
</table></div>
<div class="btnrow no-print"><button data-do="verify">Run the ledger check</button></div>
<p id="check-result" class="msg ${checkResult && checkResult.length ? 'error' : ''}" role="status">${checkHtml()}</p>

<h2>Journal</h2>
<p class="notice">Entries are never edited or deleted. A mistake is fixed by a reversing entry that mirrors the original; an entry can be reversed once, and a reversal cannot be reversed. In the real app the database also refuses UPDATE and DELETE through triggers. This demo has no database, so it simply offers no edit path.</p>
<div class="field" style="max-width:20rem"><label for="journal-filter">Show entries touching</label><select id="journal-filter" data-filter>${options([{ value: '', label: 'All accounts' }, ...acctOptions], filter)}</select></div>
<div class="tablewrap"><table class="stack">
  <caption class="sr">Latest journal entries</caption>
  <thead><tr><th scope="col" class="num">No.</th><th scope="col">Date</th><th scope="col">Description and lines</th><th scope="col" class="num">KES</th><th scope="col"><span class="sr">Action</span></th></tr></thead>
  <tbody>${entries.map((e) => {
    const total = e.lines.reduce((a, l) => a + l.debit, 0);
    const cid = contribByEntry.get(e.id);
    const done = reversedIds.has(e.id);
    return `<tr><td class="num" data-label="No.">${e.id}</td><td data-label="Date">${dateLabel(e.date)}</td><td data-label="Entry"><strong>${esc(e.description)}</strong><br><span class="muted">${e.lines.map((l) => `${l.debit ? 'Dr' : 'Cr'} ${esc(accountName(l.account))}${l.memberId ? ` (${esc(store.member(l.memberId).name)})` : ''} ${num(l.debit || l.credit)}`).join('; ')}</span></td><td class="num" data-label="Amount">${num(total)}</td><td class="act">${e.reversesEntryId !== null ? '<span class="muted">Reversal</span>' : done ? '<span class="muted">Reversed</span>' : cid ? `<button class="quiet small" data-do="reverse" data-id="${cid}" aria-label="Reverse entry ${e.id}">Reverse</button>` : ''}</td></tr>`;
  }).join('')}</tbody>
</table></div>
<p class="muted">Latest ${entries.length} of ${s.entries.length} entries${filter ? ` touching ${esc(accountName(filter))}` : ''}. Reversal is offered for contribution payments, as in the real app.</p>

<h2>Try to break the ledger</h2>
<p class="notice">This probe is demo-only: the real app has no screen for posting raw entries. It calls the same <code>post</code> rule the app's services use. Make the two sides different and see it refuse; make them equal and it posts, and the trial balance stays balanced.</p>
<form id="probe-form" data-form="probe" novalidate>
  <div class="row">
    ${field('probe-debit-account', 'Debit account', `<select id="probe-debit-account">${options(acctOptions, '1000')}</select>`)}
    ${field('probe-debit', 'Debit amount (KES)', '<input id="probe-debit" type="text" inputmode="decimal" autocomplete="off" value="1,000">')}
  </div>
  <div class="row">
    ${field('probe-credit-account', 'Credit account', `<select id="probe-credit-account">${options(acctOptions, '2900')}</select>`)}
    ${field('probe-credit', 'Credit amount (KES)', '<input id="probe-credit" type="text" inputmode="decimal" autocomplete="off" value="900">')}
  </div>
  ${errorSlot}
  <button type="submit" class="quiet">Post entry</button>
</form>
`,
  };
}

const amount = (form, id) => {
  const raw = form.querySelector(`#${id}`).value.trim();
  try { const c = parseMoney(raw); if (c > 0) return c; } catch (e) { if (!(e instanceof InvalidInput)) throw e; }
  setFieldError(form, id, 'Enter an amount in shillings, more than zero.');
  return null;
};

export const forms = {
  async probe(form) {
    const d = amount(form, 'probe-debit');
    const c = amount(form, 'probe-credit');
    if (d === null || c === null) return;
    const da = form.querySelector('#probe-debit-account').value;
    const ca = form.querySelector('#probe-credit-account').value;
    await submitAction(form, (s) => post(s, store.today, 'Demo probe', [debit(da, d), credit(ca, c)]), () => `Posted ${format(d)} against ${format(c)}. It balanced, so the ledger accepted it.`);
  },
};

export const clicks = {
  verify() {
    checkResult = verify(store.state);
    const el = document.getElementById('check-result');
    if (el) { el.className = `msg ${checkResult.length ? 'error' : ''}`; el.innerHTML = checkHtml(); }
  },
  async reverse(el) {
    const id = Number(el.dataset.id);
    await buttonAction((s) => voidContribution(s, id, 'Reversed from the journal in the demo', store.today), 'Payment voided with a reversing entry. The books still balance.');
  },
};

export const changes = {
  '*'(form, event) { if (event.target.matches('[data-filter]')) { filter = event.target.value; store.emit(); document.getElementById('journal-filter')?.focus(); } },
};
export const resetBooks = () => { checkResult = null; filter = ''; };