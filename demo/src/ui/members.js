import { store } from '../store.js';
import { CODE, balance } from '../domain/ledger.js';
import * as L from '../domain/loans.js';
import { dateLabel, periodLabel } from '../domain/dates.js';
import { esc, kes, num, phone, titleCase } from './dom.js';
import { monthCells, lastPeriods } from './common.js';

export function view(params) {
  return params[0] ? statement(Number(params[0])) : list();
}

function owes(s, m) {
  return s.loans.filter((l) => l.memberId === m.id && L.isOutstanding(l.status)).reduce((a, l) => a + L.outstandingTotal(l), 0);
}

function list() {
  const s = store.state;
  const periods = lastPeriods(store.today, 1);
  return {
    title: 'Members',
    html: `
<h1>Members</h1>
<p class="lede">${s.members.filter((m) => m.active).length} invented members. Open anyone to read their statement, the way a member sees it in the real app.</p>
<div class="tablewrap"><table class="stack">
  <caption class="sr">Members</caption>
  <thead><tr><th scope="col" class="num">No.</th><th scope="col">Name</th><th scope="col">Role</th><th scope="col">Phone</th><th scope="col" class="num">Savings (KES)</th><th scope="col" class="num">Owes on loans (KES)</th><th scope="col">This month</th></tr></thead>
  <tbody>${s.members.map((m) => {
    const cell = monthCells(s, m, periods, store.today)[0];
    const label = { paid: 'Paid', part: 'Part paid', missed: 'Owes', due: 'Due', none: '' }[cell.state];
    return `<tr><td class="num" data-label="No.">${m.no}</td><th scope="row" data-label="Name"><a class="cell-link" href="#/members/${m.id}">${esc(m.name)}</a></th><td data-label="Role">${titleCase(m.role)}</td><td data-label="Phone">${esc(phone(m.phone))}</td><td class="num" data-label="Savings">${num(balance(s, CODE.savings, m.id))}</td><td class="num" data-label="Owes">${owes(s, m) ? num(owes(s, m)) : ''}</td><td data-label="This month" class="${cell.state === 'missed' ? 'late' : ''}">${label}</td></tr>`;
  }).join('')}</tbody>
</table></div>`,
  };
}

function statement(id) {
  const s = store.state;
  const m = store.member(id);
  if (!m) return { title: 'Member not found', html: '<h1>Member not found</h1><p><a href="#/members">All members</a></p>' };
  const today = store.today;
  const savings = balance(s, CODE.savings, m.id);
  const mgr = balance(s, CODE.pot, m.id);
  const loans = [...s.loans].filter((l) => l.memberId === m.id).reverse();
  const open = loans.filter((l) => L.isOutstanding(l.status));
  const arrears = open.reduce((a, l) => a + L.arrears(l, today), 0);
  let next = null; let nextLoan = null;
  for (const l of open) {
    const c = L.nextInstallment(l);
    if (c && (!next || c.dueOn < next.dueOn)) { next = c; nextLoan = l; }
  }
  // Savings history from the ledger, newest first.
  let running = 0;
  const history = [];
  for (const e of s.entries) {
    for (const l of e.lines) {
      if (l.account === CODE.savings && l.memberId === m.id) {
        const delta = l.credit - l.debit;
        running += delta;
        history.push({ date: e.date, description: e.description, delta, balance: running });
      }
    }
  }
  history.reverse();
  const periods = lastPeriods(today, 6);
  const cells = monthCells(s, m, periods, today);

  return {
    title: `Statement: ${m.name}`,
    html: `
<p class="no-print"><a href="#/members">All members</a></p>
<h1>Statement: ${esc(m.name)}</h1>
<p class="lede">Member ${m.no}, ${esc(m.role)}, ${esc(phone(m.phone))}. As at ${dateLabel(today)}. Built from the ledger and the loan schedules.</p>
<dl class="figures" aria-label="Summary">
  <div><dt>Savings</dt><dd>${kes(savings)}</dd></div>
  <div><dt>Merry-go-round paid in</dt><dd>${kes(mgr)}</dd></div>
  <div><dt>Owed on loans</dt><dd>${kes(open.reduce((a, l) => a + L.outstandingTotal(l), 0))}${arrears ? `<small class="late">${kes(arrears)} overdue</small>` : ''}</dd></div>
  <div><dt>Can borrow up to</dt><dd>${kes(L.availableToBorrow(s, m))}<small>${s.chama.loanLimitMultiple}× savings, less loans out</small></dd></div>
</dl>
${next ? `<p>Next instalment: ${kes(L.outstanding(next))} on ${dateLabel(next.dueOn)} (<a href="#/loans/${nextLoan.id}">loan ${nextLoan.id}</a>).</p>` : ''}
<p class="no-print"><button class="quiet" data-do="print">Print or save as PDF</button></p>

<h2>Savings, last six months</h2>
<div class="tablewrap"><table class="grid"><caption class="sr">Savings paid by month</caption>
  <thead><tr>${periods.map((p) => `<th scope="col" class="num">${periodLabel(p)}</th>`).join('')}</tr></thead>
  <tbody><tr>${cells.map((c) => `<td class="c-${c.state}">${c.state === 'paid' ? num(c.paid) : c.state === 'part' ? `${num(c.paid)} of ${num(c.expected)}` : c.state === 'missed' ? 'owes' : c.state === 'due' ? 'due' : ''}</td>`).join('')}</tr></tbody></table></div>

<h2>Savings history</h2>
<div class="tablewrap"><table class="stack"><caption class="sr">Savings ledger for ${esc(m.name)}</caption>
  <thead><tr><th scope="col">Date</th><th scope="col">What</th><th scope="col" class="num">Amount (KES)</th><th scope="col" class="num">Balance (KES)</th></tr></thead>
  <tbody>${history.slice(0, 30).map((h) => `<tr><td data-label="Date">${dateLabel(h.date)}</td><td data-label="What">${esc(h.description)}</td><td class="num" data-label="Amount">${num(h.delta)}</td><td class="num" data-label="Balance">${num(h.balance)}</td></tr>`).join('')}</tbody></table></div>
${history.length > 30 ? `<p class="muted">Showing the latest 30 of ${history.length} lines.</p>` : ''}

<h2>Loans</h2>
${loans.length ? `<ul class="plain">${loans.map((l) => `<li><a href="#/loans/${l.id}">Loan ${l.id}</a>: ${kes(l.principalCents)} over ${l.termMonths} months, <span class="st-${l.status}">${esc(L.STATUS_LABEL[l.status])}</span>${L.isOutstanding(l.status) ? `, ${kes(L.outstandingTotal(l))} still owed` : ''}</li>`).join('')}</ul>` : '<p>No loans.</p>'}
`,
  };
}

export const clicks = { print() { window.print(); } };
