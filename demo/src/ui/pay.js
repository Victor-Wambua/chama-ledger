import { store } from '../store.js';
import { CODE, balance, accountName } from '../domain/ledger.js';
import { recordContribution, voidContribution, KIND_LABEL } from '../domain/contributions.js';
import { periodLabel, dateLabel } from '../domain/dates.js';
import { esc, kes, field, errorSlot, memberOptions, options, num } from './dom.js';
import { readAmount, readDate, submitAction, buttonAction } from './common.js';

const defaultMember = (s) => s.members.find((m) => m.no === 4)?.id ?? 1;

export function view() {
  const s = store.state;
  const recent = s.contributions.filter((c) => !c.voidedAt).slice(-60);
  // One row per payment (a payment spread over months has several contribution rows).
  const seen = new Set();
  const payments = [];
  for (const c of [...recent].reverse()) {
    if (seen.has(c.entryId)) continue;
    seen.add(c.entryId);
    payments.push(c);
    if (payments.length >= 10) break;
  }
  const paymentTotal = (entryId) => s.contributions.filter((x) => x.entryId === entryId).reduce((a, x) => a + x.amountCents, 0);

  return {
    title: 'Record a contribution',
    html: `
<h1>Record a contribution</h1>
<p class="lede">Savings go to the oldest unpaid month first. Whatever is left over counts for the month the money arrived in. The whole payment is one balanced journal entry, however many months it covers.</p>

<div class="cols two">
<div>
<form id="pay-form" data-form="pay" novalidate>
  ${field('pay-member', 'Member', `<select id="pay-member">${memberOptions(s, defaultMember(s))}</select>`, 'Atieno Wekesa (4) has missed a month or two, so a large payment clears arrears first.')}
  ${field('pay-amount', 'Amount (KES)', '<input id="pay-amount" type="text" inputmode="decimal" autocomplete="off" value="4,500">', 'For example 1500 or 1,500.50.')}
  ${field('pay-date', 'Date paid', `<input id="pay-date" type="date" value="${store.today}" max="${store.today}">`)}
  <fieldset class="field"><legend>Kind</legend><div class="radios">
    <label><input type="radio" name="pay-kind" value="savings" checked> Savings</label>
    <label><input type="radio" name="pay-kind" value="merry_go_round"> Merry-go-round</label>
  </div></fieldset>
  ${field('pay-method', 'Method', `<select id="pay-method">${options([{ value: 'cash', label: 'Cash' }, { value: 'mpesa', label: 'M-Pesa' }, { value: 'bank', label: 'Bank' }], 'cash')}</select>`)}
  ${errorSlot}
  <div class="btnrow"><button type="submit">Record payment</button></div>
</form>
</div>
<div>
  <div id="pay-result" class="result" tabindex="-1"></div>
  <h2 style="margin-top:0;border-top:0;padding-top:0">Latest payments</h2>
  <div class="tablewrap"><table class="stack">
    <caption class="sr">Latest payments</caption>
    <thead><tr><th scope="col">Date</th><th scope="col">Member</th><th scope="col">Kind</th><th scope="col" class="num">Amount (KES)</th><th scope="col"><span class="sr">Action</span></th></tr></thead>
    <tbody>${payments.map((c) => {
      const m = s.members.find((x) => x.id === c.memberId);
      const total = paymentTotal(c.entryId);
      return `<tr><td data-label="Date">${dateLabel(c.paidOn)}</td><th scope="row" data-label="Member">${esc(m.name)}</th><td data-label="Kind">${KIND_LABEL[c.kind]}</td><td class="num" data-label="Amount">${num(total)}</td><td class="act"><button class="quiet small" data-do="void" data-id="${c.id}" aria-label="Void the ${num(total)} payment from ${esc(m.name)} on ${dateLabel(c.paidOn)}">Void</button></td></tr>`;
    }).join('')}</tbody>
  </table></div>
  <p class="muted">Voiding posts a reversing entry. The original entry stays in the books, and a payment can be voided once.</p>
</div>
</div>
`,
  };
}

export const forms = {
  async pay(form) {
    const cents = readAmount(form, 'pay-amount');
    const date = readDate(form, 'pay-date');
    if (cents === null || date === null) return;
    const memberId = Number(form.querySelector('#pay-member').value);
    const kind = form.querySelector('input[name="pay-kind"]:checked').value;
    const method = form.querySelector('#pay-method').value;
    if (date > store.today) { form.querySelector('#pay-date').setAttribute('aria-invalid', 'true'); form.querySelector('#pay-date-error').textContent = 'The date cannot be in the future.'; return; }
    let rows; let entryId;
    const r = await submitAction(form, (s) => {
      const m = s.members.find((x) => x.id === memberId);
      rows = recordContribution(s, m, cents, date, { kind, method });
      entryId = rows[0].entryId;
      return rows;
    }, () => `Recorded ${kes(cents)} from ${esc(store.member(memberId).name)}. The books still balance.`);
    if (!r.ok) return;
    const s = store.state;
    const m = store.member(memberId);
    const entry = s.entries.find((e) => e.id === entryId);
    const out = document.getElementById('pay-result');
    out.innerHTML = `
      <h3>Where the ${kes(cents)} went</h3>
      <div class="tablewrap"><table><caption class="sr">Months covered</caption><thead><tr><th scope="col">${kind === 'savings' ? 'Month' : 'Round month'}</th><th scope="col" class="num">KES</th></tr></thead>
      <tbody>${rows.map((x) => `<tr><td>${periodLabel(x.period)}</td><td class="num">${num(x.amountCents)}</td></tr>`).join('')}</tbody></table></div>
      <h3>Journal entry #${entry.id}</h3>
      <div class="tablewrap"><table><caption class="sr">Journal lines</caption><thead><tr><th scope="col">Account</th><th scope="col" class="num">Debit</th><th scope="col" class="num">Credit</th></tr></thead>
      <tbody>${entry.lines.map((l) => `<tr><td>${esc(accountName(l.account))}${l.memberId ? ` · ${esc(store.member(l.memberId).name)}` : ''}</td><td class="num">${l.debit ? num(l.debit) : ''}</td><td class="num">${l.credit ? num(l.credit) : ''}</td></tr>`).join('')}</tbody></table></div>
      <p>${esc(m.name)}'s savings are now ${kes(balance(s, CODE.savings, m.id))}.</p>`;
    out.focus();
  },
};

export const clicks = {
  async void(el) {
    const id = Number(el.dataset.id);
    await buttonAction((s) => voidContribution(s, id, 'Voided in the demo', store.today), 'Payment voided with a reversing entry. The books still balance.');
  },
};
