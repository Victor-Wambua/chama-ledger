// Port of App\Contributions\ContributionService: arrears-first allocation of a payment.
import { LedgerError } from './errors.js';
import { CODE, post, reverse, debit, credit } from './ledger.js';
import { endOfMonth, periodOf, periodRange } from './dates.js';

export const KIND_LABEL = { savings: 'Savings', merry_go_round: 'Merry-go-round' };

/** What a member owes for a month: nothing before they joined or once inactive. */
export function expected(state, member, period, kind = 'savings') {
  if (!member.active || member.joinedOn > endOfMonth(`${period}-01`)) return 0;
  return kind === 'savings' ? state.chama.contributionCents : state.chama.mgrContributionCents;
}

function splits(state, member, amount, paidOn, kind, period) {
  const paidPeriod = periodOf(paidOn);
  if (period !== null && period !== undefined) return new Map([[period, amount]]);
  if (kind !== 'savings') return new Map([[paidPeriod, amount]]);

  const start = member.joinedOn > state.chama.cycleStartedOn ? member.joinedOn : state.chama.cycleStartedOn;
  const paidSoFar = new Map();
  for (const c of state.contributions) {
    if (c.voidedAt || c.memberId !== member.id || c.kind !== 'savings') continue;
    paidSoFar.set(c.period, (paidSoFar.get(c.period) ?? 0) + c.amountCents);
  }

  let remaining = amount;
  const out = new Map();
  for (const p of periodRange(start, paidOn)) {
    if (remaining === 0) break;
    const shortfall = expected(state, member, p) - (paidSoFar.get(p) ?? 0);
    if (shortfall > 0) {
      const take = Math.min(shortfall, remaining);
      out.set(p, take);
      remaining -= take;
    }
  }
  if (remaining > 0) out.set(paidPeriod, (out.get(paidPeriod) ?? 0) + remaining);
  return out;
}

/**
 * Record one payment. Savings with no explicit month go to the oldest unpaid month
 * first; any surplus counts towards the month the money arrived in. One journal entry.
 */
export function recordContribution(state, member, amount, paidOn, opts = {}) {
  const { kind = 'savings', method = 'cash', reference = null, period = null, debitAccount = CODE.cash, mpesaTxId = null } = opts;
  if (!(amount > 0)) throw new LedgerError('A contribution must be more than zero.');
  const split = splits(state, member, amount, paidOn, kind, period);
  const creditAccount = kind === 'savings' ? CODE.savings : CODE.pot;
  const entry = post(
    state, paidOn,
    `${KIND_LABEL[kind]} from ${member.name}${reference ? ` (${reference})` : ''}`,
    [debit(debitAccount, amount, member.id), credit(creditAccount, amount, member.id)],
  );
  const rows = [];
  for (const [p, cents] of split) {
    const row = {
      id: state.seq.contribution++, memberId: member.id, kind, period: p, amountCents: cents,
      paidOn: String(paidOn).slice(0, 10), method, reference, entryId: entry.id, mpesaTxId, voidedAt: null, voidEntryId: null,
    };
    state.contributions.push(row);
    rows.push(row);
  }
  return rows;
}

/** Cancel a payment recorded in error: every month it covered is voided, one reversing entry. */
export function voidContribution(state, contributionId, reason, today) {
  const target = state.contributions.find((c) => c.id === contributionId);
  if (!target) throw new LedgerError('No such payment.');
  const group = state.contributions.filter((c) => c.entryId === target.entryId);
  if (group.some((c) => c.voidedAt)) throw new LedgerError('This payment has already been voided.');
  const reversal = reverse(state, target.entryId, reason, today);
  for (const c of group) { c.voidedAt = String(today).slice(0, 10); c.voidEntryId = reversal.id; }
}
