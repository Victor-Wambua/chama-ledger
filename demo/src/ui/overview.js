import { store } from '../store.js';
import { CODE, balance, trialBalance } from '../domain/ledger.js';
import { outstandingPrincipal, isOutstanding, arrears } from '../domain/loans.js';
import { periodShort } from '../domain/dates.js';
import { esc, kes, num } from './dom.js';
import { monthCells, lastPeriods } from './common.js';

export function view() {
  const s = store.state;
  const today = store.today;
  const tb = trialBalance(s);
  const savings = balance(s, CODE.savings);
  const loansOut = s.loans.filter((l) => isOutstanding(l.status)).reduce((a, l) => a + outstandingPrincipal(l), 0);
  const pot = balance(s, CODE.pot);
  const potSize = s.chama.mgrContributionCents * s.slots.length;
  const unidentified = balance(s, CODE.unidentified);

  const awaiting = s.loans.filter((l) => l.status === 'applied').length;
  const toPay = s.loans.filter((l) => l.status === 'approved').length;
  const unmatched = s.mpesaTx.filter((t) => t.status === 'unmatched').length;
  const behind = s.loans.filter((l) => isOutstanding(l.status) && arrears(l, today) > 0).length;
  const swaps = s.swaps.filter((x) => x.status === 'pending').length;
  const items = [
    awaiting && `<a href="#/loans">${awaiting} loan application${awaiting > 1 ? 's' : ''} waiting for a decision</a>`,
    toPay && `<a href="#/loans">${toPay} approved loan${toPay > 1 ? 's' : ''} waiting to be paid out</a>`,
    unmatched && `<a href="#/mpesa">${unmatched} M-Pesa payment${unmatched > 1 ? 's' : ''} waiting to be matched to a member</a>`,
    behind && `<a href="#/loans">${behind} loan${behind > 1 ? 's' : ''} behind on repayments</a>`,
    swaps && `<a href="#/rotation">${swaps} merry-go-round swap request${swaps > 1 ? 's' : ''} for the chairperson</a>`,
  ].filter(Boolean);

  const periods = lastPeriods(today, 6);
  const active = s.members.filter((m) => m.active);
  const gridRows = active.map((m) => {
    const cells = monthCells(s, m, periods, today);
    return `<tr><th scope="row">${esc(m.name)}</th>${cells.map((c) => {
      const text = c.state === 'paid' ? num(c.paid) : c.state === 'part' ? `${num(c.paid)} of ${num(c.expected)}` : c.state === 'missed' ? 'owes' : c.state === 'due' ? 'due' : '';
      return `<td class="c-${c.state}">${text}</td>`;
    }).join('')}</tr>`;
  }).join('');
  const paidNow = active.filter((m) => monthCells(s, m, periods, today).at(-1).state === 'paid').length;

  return {
    title: 'Overview',
    html: `
<h1>${esc(s.chama.name)}</h1>
<p class="lede">${active.length} invented members and ${s.entries.length} journal entries. Every figure below is read from the ledger; none of it is typed in.</p>

<h2 id="try">Try this</h2>
<ol class="try">
  <li><a href="#/pay">Record a contribution</a> and see which months it clears, oldest first.</li>
  <li><a href="#/loans">Apply for a loan</a>, approve it as two different officials, pay it out as the treasurer and read the schedule.</li>
  <li><a href="#/rotation">Run a merry-go-round round</a>: the pot has to be full before it pays out.</li>
  <li><a href="#/mpesa">Import an M-Pesa statement</a>, then import it again. Nothing is counted twice.</li>
  <li><a href="#/members">Open a member's statement</a>, then check the <a href="#/books">books</a> still balance.</li>
</ol>
<p class="muted notice">Your changes stay in this browser only. Use Reset demo data in the left column to start again.</p>

<dl class="figures" aria-label="Key figures">
  <div><dt>Cash and M-Pesa</dt><dd>${kes(balance(s, CODE.cash))}</dd></div>
  <div><dt>Member savings</dt><dd>${kes(savings)}<small>Owed back to members</small></dd></div>
  <div><dt>Loans outstanding</dt><dd>${kes(loansOut)}<small>${savings ? Math.round((loansOut / savings) * 100) : 0}% of savings is lent out</small></dd></div>
  <div><dt>Merry-go-round pot</dt><dd>${kes(pot)}<small>Round pays ${kes(potSize)}</small></dd></div>
  <div><dt>Unidentified receipts</dt><dd>${kes(unidentified)}<small>M-Pesa money nobody has claimed yet</small></dd></div>
</dl>

<h2>Needs attention</h2>
${items.length ? `<ul class="plain">${items.map((i) => `<li>${i}</li>`).join('')}</ul>` : '<p>Nothing is waiting.</p>'}

<h2>Trial balance</h2>
<p class="notice">Every entry has equal debits and credits, so these two totals can never differ. If they ever did, the ledger check on the <a href="#/books">Books</a> page would say so.</p>
<div class="tablewrap"><table>
  <caption class="sr">Trial balance</caption>
  <thead><tr><th scope="col">Code</th><th scope="col">Account</th><th scope="col" class="num">Debit (KES)</th><th scope="col" class="num">Credit (KES)</th></tr></thead>
  <tbody>${tb.rows.map((r) => `<tr><td class="mono">${r.code}</td><th scope="row">${esc(r.name)}</th><td class="num">${r.debit ? num(r.debit) : ''}</td><td class="num">${r.credit ? num(r.credit) : ''}</td></tr>`).join('')}</tbody>
  <tfoot><tr><td></td><th scope="row">Total</th><td class="num">${num(tb.totalDebits)}</td><td class="num">${num(tb.totalCredits)}</td></tr></tfoot>
</table></div>

<h2>Who has paid</h2>
<p class="notice">Savings of ${kes(s.chama.contributionCents)} a month, due by the ${s.chama.dueDay}th with ${s.chama.fineGraceDays} days of grace. ${paidNow} of ${active.length} members are paid up for this month.</p>
<div class="tablewrap"><table class="grid">
  <caption class="sr">Savings paid by member and month, in KES</caption>
  <thead><tr><th scope="col">Member</th>${periods.map((p) => `<th scope="col" class="num">${periodShort(p)}</th>`).join('')}</tr></thead>
  <tbody>${gridRows}</tbody>
</table></div>
<p class="muted">A figure is what was paid. “owes” is past the grace period with nothing paid; “due” is still inside it.</p>
`,
  };
}
