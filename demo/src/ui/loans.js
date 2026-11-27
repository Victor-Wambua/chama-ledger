import { store } from '../store.js';
import * as L from '../domain/loans.js';
import { dateLabel } from '../domain/dates.js';
import { esc, kes, num, field, errorSlot, memberOptions, options, setFieldError } from './dom.js';
import { readAmount, readDate, submitAction, buttonAction } from './common.js';

const bpsText = (bps) => `${(bps / 100).toFixed(2).replace(/\.?0+$/, '')}%`;
const statusCell = (st) => `<span class="st-${st}">${esc(L.STATUS_LABEL[st])}</span>`;

function scheduleTable(rows, caption) {
  const total = rows.reduce((a, r) => ({ p: a.p + r.principal, i: a.i + r.interest }), { p: 0, i: 0 });
  return `<div class="tablewrap"><table>
    <caption class="sr">${esc(caption)}</caption>
    <thead><tr><th scope="col" class="num">No.</th><th scope="col">Due</th><th scope="col" class="num">Principal</th><th scope="col" class="num">Interest</th><th scope="col" class="num">Instalment</th></tr></thead>
    <tbody>${rows.map((r) => `<tr><td class="num">${r.number}</td><td>${dateLabel(r.dueOn)}</td><td class="num">${num(r.principal)}</td><td class="num">${num(r.interest)}</td><td class="num">${num(r.principal + r.interest)}</td></tr>`).join('')}</tbody>
    <tfoot><tr><th scope="row" colspan="2">Total (KES)</th><td class="num">${num(total.p)}</td><td class="num">${num(total.i)}</td><td class="num">${num(total.p + total.i)}</td></tr></tfoot>
  </table></div>`;
}

/** The preview a borrower sees before applying. The real schedule is fixed when the treasurer pays out. */
export function previewHtml() {
  const form = document.getElementById('loan-apply');
  if (!form) return '';
  const s = store.state;
  const member = store.member(form.querySelector('#loan-member').value);
  const available = L.availableToBorrow(s, member);
  let body = '<p class="muted">Enter an amount and a number of months to preview the schedule.</p>';
  const raw = form.querySelector('#loan-amount').value.trim();
  const months = Number(form.querySelector('#loan-months').value);
  if (raw !== '' && Number.isInteger(months) && months >= 1 && months <= s.chama.loanMaxTermMonths) {
    try {
      const cents = Math.round(Number(raw.replace(/[, ]/g, '')) * 100);
      if (cents > 0 && /^[\d,]+(\.\d{1,2})?$/.test(raw.replace(/ /g, ''))) {
        const rows = L.generateSchedule(cents, s.chama.loanMethod, s.chama.loanBps, months, store.today);
        body = `<h3>Preview: ${kes(cents)} over ${months} month${months > 1 ? 's' : ''}</h3>${scheduleTable(rows, 'Repayment schedule preview')}
          <p class="muted">${L.METHOD_LABEL[s.chama.loanMethod]} at ${bpsText(s.chama.loanBps)} a month, counted from ${dateLabel(store.today)}. The schedule is fixed on the day the loan is paid out.</p>`;
      }
    } catch { /* invalid typing in progress: keep the hint */ }
  }
  return `<p id="loan-available">${esc(member.name)} can borrow up to <strong>${kes(available)}</strong> (${s.chama.loanLimitMultiple}× savings, less loans already out).</p>${body}`;
}

export function view(params) {
  return params[0] ? detail(Number(params[0])) : index();
}

function index() {
  const s = store.state;
  const c = s.chama;
  const rows = [...s.loans].reverse();
  return {
    title: 'Loans',
    html: `
<h1>Loans</h1>
<p class="lede">Up to ${c.loanLimitMultiple}× a member's savings, at ${bpsText(c.loanBps)} a month (${L.METHOD_LABEL[c.loanMethod].toLowerCase()}), over 1 to ${c.loanMaxTermMonths} months. ${c.approvalsRequired} different officials must approve, never the borrower, and only the treasurer pays out.</p>

<div class="tablewrap"><table class="stack">
  <caption class="sr">All loans</caption>
  <thead><tr><th scope="col">Loan</th><th scope="col">Borrower</th><th scope="col" class="num">Amount (KES)</th><th scope="col">Terms</th><th scope="col">Status</th><th scope="col" class="num">Still owed (KES)</th><th scope="col">Next due</th></tr></thead>
  <tbody>${rows.map((l) => {
    const m = store.member(l.memberId);
    const next = L.nextInstallment(l);
    const owing = L.isOutstanding(l.status) ? L.arrears(l, store.today) : 0;
    return `<tr><th scope="row" data-label="Loan"><a class="cell-link" href="#/loans/${l.id}">Loan ${l.id}</a></th><td data-label="Borrower">${esc(m.name)}</td><td class="num" data-label="Amount">${num(l.principalCents)}</td><td data-label="Terms">${l.termMonths} months, ${L.METHOD_LABEL[l.method].toLowerCase()}</td><td data-label="Status">${statusCell(l.status)}${l.status === 'applied' ? ` (${L.approvalCount(l)} of ${c.approvalsRequired} approvals)` : ''}</td><td class="num" data-label="Still owed">${L.isOutstanding(l.status) ? num(L.outstandingTotal(l)) : ''}</td><td data-label="Next due">${next && L.isOutstanding(l.status) ? `${dateLabel(next.dueOn)}${owing > 0 ? ' <span class="late">(overdue)</span>' : ''}` : ''}</td></tr>`;
  }).join('')}</tbody>
</table></div>

<div class="cols even">
<div>
<h2>Apply for a loan</h2>
<form id="loan-apply" data-form="loan-apply" data-live novalidate>
  ${field('loan-member', 'Borrower', `<select id="loan-member">${memberOptions(s, 15)}</select>`)}
  <div class="row">
    ${field('loan-amount', 'Amount (KES)', '<input id="loan-amount" type="text" inputmode="decimal" autocomplete="off" value="12,000">')}
    ${field('loan-months', 'Months to repay', `<input id="loan-months" type="number" min="1" max="${c.loanMaxTermMonths}" step="1" value="6">`)}
  </div>
  ${field('loan-purpose', 'Purpose (optional)', '<input id="loan-purpose" type="text" maxlength="120" autocomplete="off">')}
  ${errorSlot}
  <div class="btnrow"><button type="submit">Submit application</button></div>
  <div id="loan-preview" aria-live="polite">${''}</div>
</form>
</div>
<div>
<h2>Loan rules</h2>
<p class="notice">On the real app's Rules page the chairperson sets these. They apply to new applications only.</p>
<form id="loan-rules" data-form="loan-rules" novalidate>
  <div class="row">
    ${field('rules-rate', 'Interest per month (%)', `<input id="rules-rate" type="text" inputmode="decimal" autocomplete="off" value="${(c.loanBps / 100).toFixed(2)}">`)}
    ${field('rules-method', 'Method', `<select id="rules-method">${options([{ value: 'flat', label: 'Flat rate' }, { value: 'reducing', label: 'Reducing balance' }], c.loanMethod)}</select>`, 'Flat charges interest on the full amount every month.')}
  </div>
  ${errorSlot}
  <button type="submit" class="quiet">Save rules</button>
</form>

<h2>Daily checks</h2>
<p class="notice">The real app runs these from its scheduler (<code>php artisan chama:loan-checks --date=…</code>). They add a one-off penalty to each overdue instalment and flag loans that are far behind as in default.</p>
<form id="loan-checks" data-form="loan-checks" novalidate>
  ${field('checks-date', 'Run as at', `<input id="checks-date" type="date" value="${store.today}">`, `Default flag after ${c.defaultAfterDays} days; penalty ${bpsText(c.penaltyBps)} of the unpaid instalment. Try a date two months ahead.`)}
  ${errorSlot}
  <button type="submit" class="quiet">Run checks</button>
</form>
</div>
</div>
`,
  };
}

function detail(id) {
  const s = store.state;
  const loan = s.loans.find((l) => l.id === id);
  if (!loan) return { title: 'Loan not found', html: '<h1>Loan not found</h1><p><a href="#/loans">Back to loans</a></p>' };
  const m = store.member(loan.memberId);
  const c = s.chama;
  const today = store.today;
  const open = L.isOutstanding(loan.status);
  const next = L.nextInstallment(loan);
  const arrears = open ? L.arrears(loan, today) : 0;

  const approvals = loan.approvals.length
    ? `<ul class="plain">${loan.approvals.map((a) => `<li>${esc(store.member(a.memberId).name)} (${esc(store.member(a.memberId).role)}) ${a.decision === 'approve' ? 'approved' : 'rejected'}</li>`).join('')}</ul>` : '<p class="muted">No decisions yet.</p>';

  let actions = '';
  if (loan.status === 'applied') {
    actions = `<p>Acting as <strong>${esc(store.actor.name)}</strong> (${esc(store.actor.role)}). Switch who you are acting as in the left column to cast the second approval.</p>
      <div class="btnrow"><button data-do="decide" data-id="${loan.id}" data-approve="1">Approve</button><button class="quiet" data-do="decide" data-id="${loan.id}" data-approve="0">Reject</button></div>`;
  } else if (loan.status === 'approved') {
    actions = `<p>Approved by ${L.approvalCount(loan)} officials. Only the treasurer can pay it out. You are acting as <strong>${esc(store.actor.name)}</strong> (${esc(store.actor.role)}).</p>
      <div class="btnrow"><button data-do="disburse" data-id="${loan.id}">Pay out ${kes(loan.principalCents)}</button></div>`;
  }

  const schedule = loan.installments.length ? `
    <h2>Schedule</h2>
    <div class="tablewrap"><table>
      <caption class="sr">Repayment schedule for loan ${loan.id}</caption>
      <thead><tr><th scope="col" class="num">No.</th><th scope="col">Due</th><th scope="col" class="num">Principal</th><th scope="col" class="num">Interest</th><th scope="col" class="num">Penalty</th><th scope="col" class="num">Paid</th><th scope="col" class="num">Owed</th></tr></thead>
      <tbody>${loan.installments.map((i) => {
        const paid = i.principalPaid + i.interestPaid + i.penaltyPaid;
        const late = i.dueOn < today && L.outstanding(i) > 0;
        return `<tr><td class="num">${i.number}</td><td>${dateLabel(i.dueOn)}${late ? ' <span class="late">overdue</span>' : ''}</td><td class="num">${num(i.principalCents)}</td><td class="num">${num(i.interestCents)}</td><td class="num">${i.penaltyCents ? num(i.penaltyCents) : ''}</td><td class="num">${paid ? num(paid) : ''}</td><td class="num">${L.outstanding(i) ? num(L.outstanding(i)) : ''}</td></tr>`;
      }).join('')}</tbody>
      <tfoot><tr><th scope="row" colspan="6">Still owed (KES)</th><td class="num">${num(L.outstandingTotal(loan))}</td></tr></tfoot>
    </table></div>` : '';

  const repay = open ? `
    <h2>Take a repayment</h2>
    <p class="notice">Repayments clear the oldest instalment first: penalty, then interest, then principal. A payment bigger than that instalment spills into the next one.</p>
    <div class="cols even"><div>
    <form id="repay-form" data-form="repay" data-id="${loan.id}" novalidate>
      ${field('repay-amount', 'Amount (KES)', `<input id="repay-amount" type="text" inputmode="decimal" autocomplete="off" value="${next ? (L.outstanding(next) / 100).toFixed(2) : ''}">`, next ? `Next instalment still owed: ${kes(L.outstanding(next))}.` : '')}
      ${field('repay-date', 'Date paid', `<input id="repay-date" type="date" value="${today}" max="${today}">`)}
      ${errorSlot}
      <button type="submit">Record repayment</button>
    </form>
    <div id="repay-result" class="result" tabindex="-1"></div>
    </div><div>
    <h3 style="margin-top:0">Settle early</h3>
    <p>Settling today costs <strong>${kes(L.settlementQuote(loan, today))}</strong>: all principal and penalties, interest on instalments already due and the one in progress. Interest for later months is waived.</p>
    <button class="quiet" data-do="settle" data-id="${loan.id}">Settle loan now</button>
    </div></div>` : '';

  const history = loan.repayments.length ? `
    <h2>Repayments</h2>
    <div class="tablewrap"><table class="stack"><caption class="sr">Repayments on loan ${loan.id}</caption>
      <thead><tr><th scope="col">Date</th><th scope="col" class="num">Amount</th><th scope="col" class="num">Penalty</th><th scope="col" class="num">Interest</th><th scope="col" class="num">Principal</th><th scope="col">Note</th></tr></thead>
      <tbody>${loan.repayments.map((r) => `<tr><td data-label="Date">${dateLabel(r.paidOn)}</td><td class="num" data-label="Amount">${num(r.amountCents)}</td><td class="num" data-label="Penalty">${num(r.penaltyCents)}</td><td class="num" data-label="Interest">${num(r.interestCents)}</td><td class="num" data-label="Principal">${num(r.principalCents)}</td><td data-label="Note">${r.isSettlement ? 'Settlement' : ''}${r.reference ? ` ${esc(r.reference)}` : ''}</td></tr>`).join('')}</tbody></table></div>` : '';

  return {
    title: `Loan ${loan.id}`,
    html: `
<p><a href="#/loans">All loans</a></p>
<h1>Loan ${loan.id}: ${esc(m.name)}</h1>
<p class="lede">${statusCell(loan.status)}. ${kes(loan.principalCents)} over ${loan.termMonths} months, ${L.METHOD_LABEL[loan.method].toLowerCase()} at ${bpsText(loan.bps)} a month.${loan.purpose ? ` Purpose: ${esc(loan.purpose)}.` : ''}</p>
<dl class="kv">
  <dt>Applied</dt><dd>${dateLabel(loan.appliedOn)}</dd>
  ${loan.disbursedOn ? `<dt>Paid out</dt><dd>${dateLabel(loan.disbursedOn)} by ${esc(store.member(loan.disbursedBy).name)}</dd>` : ''}
  ${open ? `<dt>Still owed</dt><dd>${kes(L.outstandingTotal(loan))}</dd><dt>Overdue now</dt><dd>${arrears ? `<span class="late">${kes(arrears)}</span> (${L.daysOverdue(loan, today)} days)` : 'Nothing'}</dd>` : ''}
  ${loan.settledOn ? `<dt>Settled</dt><dd>${dateLabel(loan.settledOn)}</dd>` : ''}
  ${loan.defaultedOn ? `<dt>Flagged in default</dt><dd>${dateLabel(loan.defaultedOn)}</dd>` : ''}
</dl>
<h2>Approvals</h2>
${approvals}
${actions}
${schedule}${repay}${history}
`,
  };
}

export const forms = {
  async 'loan-apply'(form) {
    const cents = readAmount(form, 'loan-amount');
    const months = Number(form.querySelector('#loan-months').value);
    if (!Number.isInteger(months) || months < 1) setFieldError(form, 'loan-months', 'Enter a whole number of months, 1 or more.');
    if (cents === null || !Number.isInteger(months) || months < 1) return;
    const memberId = Number(form.querySelector('#loan-member').value);
    const purpose = form.querySelector('#loan-purpose').value.trim().slice(0, 120);
    let loan;
    const r = await submitAction(form, (s) => { loan = L.apply(s, s.members.find((x) => x.id === memberId), cents, months, purpose, store.today); return loan; },
      () => `Application for ${kes(cents)} from ${esc(store.member(memberId).name)} submitted. It needs two officials.`);
    if (r.ok) location.hash = `#/loans/${loan.id}`;
  },

  async 'loan-rules'(form) {
    const raw = form.querySelector('#rules-rate').value.trim();
    const m = /^(\d{1,2})(?:\.(\d{1,2}))?$/.exec(raw);
    if (!m) { setFieldError(form, 'rules-rate', 'Enter a percentage with at most two decimals, for example 5 or 1.5.'); return; }
    const bps = Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0'));
    const method = form.querySelector('#rules-method').value;
    await submitAction(form, (s) => { s.chama.loanBps = bps; s.chama.loanMethod = method; }, `Rules saved: ${bpsText(bps)} a month, ${L.METHOD_LABEL[method].toLowerCase()}. New applications use them.`);
  },

  async 'loan-checks'(form) {
    const date = readDate(form, 'checks-date');
    if (date === null) return;
    await submitAction(form, (s) => ({ penalised: L.applyOverduePenalties(s, date), flagged: L.flagDefaults(s, date) }),
      (v) => `Checks as at ${dateLabel(date)}: ${v.penalised} instalment${v.penalised === 1 ? '' : 's'} penalised, ${v.flagged.length} loan${v.flagged.length === 1 ? '' : 's'} flagged in default.`);
  },

  async repay(form) {
    const cents = readAmount(form, 'repay-amount');
    const date = readDate(form, 'repay-date');
    if (cents === null || date === null) return;
    const id = Number(form.dataset.id);
    let allocation;
    const r = await submitAction(form, (s) => { ({ allocation } = L.repay(s, id, cents, date)); }, () => `Repayment of ${kes(cents)} recorded. The books still balance.`);
    if (!r.ok) return;
    const out = document.getElementById('repay-result');
    if (out) {
      out.innerHTML = `<h3>Where the ${kes(cents)} went</h3><dl class="kv"><dt>Penalty</dt><dd>${kes(allocation.penalty)}</dd><dt>Interest</dt><dd>${kes(allocation.interest)}</dd><dt>Principal</dt><dd>${kes(allocation.principal)}</dd></dl>`;
      out.focus();
    }
  },
};

export const clicks = {
  async decide(el) {
    const id = Number(el.dataset.id);
    const approve = el.dataset.approve === '1';
    const actor = store.actor;
    const r = await buttonAction((s) => L.decide(s, id, s.members.find((x) => x.id === actor.id), approve),
      (loan) => approve ? `${esc(actor.name)} approved loan ${id}.${loan.status === 'approved' ? ' It now has enough approvals and can be paid out.' : ' It needs one more official.'}` : `${esc(actor.name)} rejected loan ${id}.`);
    if (!r.ok) scrollToFlash();
  },
  async disburse(el) {
    const id = Number(el.dataset.id);
    const actor = store.actor;
    const r = await buttonAction((s) => L.disburse(s, id, s.members.find((x) => x.id === actor.id), store.today), `Loan ${id} paid out. The schedule below is now fixed.`);
    if (!r.ok) scrollToFlash();
  },
  async settle(el) {
    const id = Number(el.dataset.id);
    const r = await buttonAction((s) => L.settle(s, id, store.today), (v) => `Loan ${id} settled for ${kes(v.repayment.amountCents)}.`);
    if (!r.ok) scrollToFlash();
  },
};

const scrollToFlash = () => document.getElementById('flash')?.scrollIntoView({ block: 'nearest' });

export const changes = {
  'loan-apply'() { const el = document.getElementById('loan-preview'); if (el) el.innerHTML = previewHtml(); },
};

export const afterRender = () => { const el = document.getElementById('loan-preview'); if (el) el.innerHTML = previewHtml(); };