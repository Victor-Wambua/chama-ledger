// Port of App\Loans: schedule maths, repayment allocation and the loan workflow.
import { InvalidInput, LoanRuleViolation } from './errors.js';
import { CODE, balance, post, debit, credit } from './ledger.js';
import { addDays, addMonthsNoOverflow, diffDays, toDateString } from './dates.js';
import { bps as applyBps, format, roundedDivide, split } from './money.js';

export const METHOD_LABEL = { flat: 'Flat rate', reducing: 'Reducing balance' };
export const STATUS_LABEL = {
  applied: 'Awaiting approval', approved: 'Approved, not yet paid out', rejected: 'Rejected',
  active: 'Active', settled: 'Settled', defaulted: 'In default',
};
export const isOutstanding = (status) => status === 'active' || status === 'defaulted';

// ------------------------------------------------------------------ schedule maths

/** Equal monthly instalment for a reducing-balance loan, rounded to the cent. */
export function emi(principal, monthlyBps, months) {
  if (monthlyBps === 0) return roundedDivide(principal, months);
  const r = monthlyBps / 10_000;
  const value = (principal * r) / (1 - (1 + r) ** -months);
  return Math.round(value); // PHP round(): half away from zero; the value is positive here
}

/** A loan's terms to a month-by-month schedule. Returns [{number, dueOn, principal, interest}]. */
export function generateSchedule(principal, method, monthlyBps, months, disbursedOn) {
  if (!(principal > 0)) throw new InvalidInput('Loan principal must be positive.');
  if (months < 1) throw new InvalidInput('A loan needs at least one instalment.');
  if (monthlyBps < 0) throw new InvalidInput('Interest rate cannot be negative.');
  const base = toDateString(disbursedOn);
  return method === 'flat' ? flat(principal, monthlyBps, months, base) : reducing(principal, monthlyBps, months, base);
}

function flat(principal, bps, months, base) {
  const totalInterest = roundedDivide(principal * bps * months, 10_000);
  const principals = split(principal, months);
  const interests = split(totalInterest, months);
  return principals.map((p, i) => ({ number: i + 1, dueOn: addMonthsNoOverflow(base, i + 1), principal: p, interest: interests[i] }));
}

function reducing(principal, bps, months, base) {
  let balanceLeft = principal;
  const payment = emi(principal, bps, months);
  const out = [];
  for (let i = 1; i <= months; i++) {
    const interest = applyBps(balanceLeft, bps);
    const part = i === months ? balanceLeft : Math.max(Math.min(payment - interest, balanceLeft), 0);
    out.push({ number: i, dueOn: addMonthsNoOverflow(base, i), principal: part, interest });
    balanceLeft -= part;
  }
  return out;
}

// ------------------------------------------------------------------ installments

export const penaltyDue = (i) => i.penaltyCents - i.penaltyPaid;
export const interestDue = (i) => i.interestCents - i.interestPaid;
export const principalDue = (i) => i.principalCents - i.principalPaid;
export const outstanding = (i) => penaltyDue(i) + interestDue(i) + principalDue(i);
export const isCleared = (i) => outstanding(i) === 0;

export const outstandingTotal = (loan) => loan.installments.reduce((s, i) => s + outstanding(i), 0);
export const outstandingPrincipal = (loan) => loan.installments.reduce((s, i) => s + i.principalCents - i.principalPaid, 0);
export const nextInstallment = (loan) => loan.installments.find((i) => !isCleared(i)) ?? null;

/** Oldest instalment first; within one: penalty, then interest, then principal. */
export function allocateRepayment(installments, amount) {
  let remaining = amount;
  const partsOut = [];
  for (const i of installments) {
    if (remaining === 0) break;
    const penalty = Math.min(remaining, penaltyDue(i)); remaining -= penalty;
    const interest = Math.min(remaining, interestDue(i)); remaining -= interest;
    const principal = Math.min(remaining, principalDue(i)); remaining -= principal;
    if (penalty + interest + principal > 0) partsOut.push({ installmentId: i.id, penalty, interest, principal });
  }
  const sum = (k) => partsOut.reduce((s, p) => s + p[k], 0);
  return { parts: partsOut, unallocated: remaining, penalty: sum('penalty'), interest: sum('interest'), principal: sum('principal') };
}

// ------------------------------------------------------------------ workflow

const loanOf = (state, id) => { const l = state.loans.find((x) => x.id === id); if (!l) throw new LoanRuleViolation('No such loan.'); return l; };
const memberOf = (state, id) => state.members.find((m) => m.id === id);
export const isOfficial = (member) => member.role !== 'member';

/** The most a member could borrow today: limit multiple x savings, less loans already out. */
export function availableToBorrow(state, member) {
  const limit = balance(state, CODE.savings, member.id) * state.chama.loanLimitMultiple;
  let committed = 0;
  for (const l of state.loans) {
    if (l.memberId !== member.id || !['applied', 'approved', 'active', 'defaulted'].includes(l.status)) continue;
    committed += isOutstanding(l.status) ? outstandingPrincipal(l) : l.principalCents;
  }
  return Math.max(limit - committed, 0);
}

export function apply(state, member, principal, termMonths, purpose, on) {
  const c = state.chama;
  if (!member.active) throw new LoanRuleViolation('Only active members can borrow.');
  if (!(principal > 0)) throw new LoanRuleViolation('The loan amount must be more than zero.');
  if (termMonths < 1 || termMonths > c.loanMaxTermMonths) {
    throw new LoanRuleViolation(`The repayment period must be between 1 and ${c.loanMaxTermMonths} months.`);
  }
  if (state.loans.some((l) => l.memberId === member.id && l.status === 'defaulted')) {
    throw new LoanRuleViolation('A member with a loan in default cannot borrow again.');
  }
  const available = availableToBorrow(state, member);
  if (principal > available) {
    throw new LoanRuleViolation(`You can borrow up to ${format(available)} (${c.loanLimitMultiple}x your savings, less what you already owe).`);
  }
  const loan = {
    id: state.seq.loan++, memberId: member.id, principalCents: principal, method: c.loanMethod, bps: c.loanBps,
    termMonths, purpose: purpose || null, status: 'applied', appliedOn: toDateString(on),
    disbursedOn: null, settledOn: null, defaultedOn: null, disbursedBy: null, disbursementEntryId: null,
    approvals: [], installments: [], repayments: [],
  };
  state.loans.push(loan);
  return loan;
}

/** An official's vote. Two distinct officials must approve, never the borrower. */
export function decide(state, loanId, official, approve, comment = null) {
  const loan = loanOf(state, loanId);
  if (!official.active || !isOfficial(official)) throw new LoanRuleViolation('Only an official of this chama can decide on a loan.');
  if (official.id === loan.memberId) throw new LoanRuleViolation('You cannot decide on your own loan.');
  if (loan.status !== 'applied') throw new LoanRuleViolation('This loan is no longer awaiting a decision.');
  if (loan.approvals.some((a) => a.memberId === official.id)) throw new LoanRuleViolation('You have already recorded your decision on this loan.');
  loan.approvals.push({ memberId: official.id, decision: approve ? 'approve' : 'reject', comment });
  if (!approve) loan.status = 'rejected';
  else if (approvalCount(loan) >= state.chama.approvalsRequired) loan.status = 'approved';
  return loan;
}

export const approvalCount = (loan) => loan.approvals.filter((a) => a.decision === 'approve').length;

/** Pay out an approved loan and fix its repayment schedule. Treasurer only. */
export function disburse(state, loanId, treasurer, on) {
  const loan = loanOf(state, loanId);
  if (treasurer.role !== 'treasurer') throw new LoanRuleViolation('Only the treasurer can pay out a loan.');
  if (treasurer.id === loan.memberId) throw new LoanRuleViolation('The treasurer cannot pay out their own loan.');
  if (loan.status !== 'approved') throw new LoanRuleViolation('Only an approved loan can be paid out.');
  if (balance(state, CODE.cash) < loan.principalCents) throw new LoanRuleViolation('The group does not have enough cash to pay out this loan.');
  const member = memberOf(state, loan.memberId);
  const entry = post(state, on, `Loan paid out to ${member.name}`, [
    debit(CODE.loans, loan.principalCents, member.id),
    credit(CODE.cash, loan.principalCents),
  ], { type: 'loan', id: loan.id });
  loan.installments = generateSchedule(loan.principalCents, loan.method, loan.bps, loan.termMonths, on).map((r) => ({
    id: state.seq.installment++, number: r.number, dueOn: r.dueOn, principalCents: r.principal, interestCents: r.interest,
    penaltyCents: 0, principalPaid: 0, interestPaid: 0, penaltyPaid: 0, penaltyAppliedOn: null,
  }));
  Object.assign(loan, { status: 'active', disbursedOn: toDateString(on), disbursedBy: treasurer.id, disbursementEntryId: entry.id });
  return loan;
}

function applyPayment(state, loan, amount, on, method, reference, isSettlement) {
  if (!isOutstanding(loan.status)) throw new LoanRuleViolation('This loan is not open for repayment.');
  if (!(amount > 0)) throw new LoanRuleViolation('The repayment must be more than zero.');
  if (amount > outstandingTotal(loan)) throw new LoanRuleViolation(`That is more than is owed (${format(outstandingTotal(loan))}).`);

  const member = memberOf(state, loan.memberId);
  const allocation = allocateRepayment(loan.installments, amount);
  const lines = [debit(CODE.cash, amount, null, `Repayment from ${member.name}`)];
  if (allocation.principal > 0) lines.push(credit(CODE.loans, allocation.principal, member.id));
  if (allocation.interest > 0) lines.push(credit(CODE.interestIncome, allocation.interest));
  if (allocation.penalty > 0) lines.push(credit(CODE.fineIncome, allocation.penalty, null, 'Loan late penalty'));

  const entry = post(state, on, `${isSettlement ? 'Loan settled by ' : 'Loan repayment from '}${member.name}`, lines, { type: 'loan', id: loan.id });
  for (const part of allocation.parts) {
    const i = loan.installments.find((x) => x.id === part.installmentId);
    i.penaltyPaid += part.penalty; i.interestPaid += part.interest; i.principalPaid += part.principal;
  }
  const repayment = {
    id: state.seq.repayment++, amountCents: amount, penaltyCents: allocation.penalty, interestCents: allocation.interest,
    principalCents: allocation.principal, paidOn: toDateString(on), method, reference, isSettlement, entryId: entry.id,
  };
  loan.repayments.push(repayment);

  if (outstandingTotal(loan) === 0) {
    Object.assign(loan, { status: 'settled', settledOn: toDateString(on) });
  } else if (loan.status === 'defaulted' && daysOverdue(loan, on) <= state.chama.defaultAfterDays) {
    Object.assign(loan, { status: 'active', defaultedOn: null });
  }
  return { repayment, allocation };
}

export function repay(state, loanId, amount, on, method = 'mpesa', reference = null) {
  return applyPayment(state, loanOf(state, loanId), amount, on, method, reference, false);
}

/** All principal and penalties, plus interest on instalments already due and the one in progress. */
export function settlementQuote(loan, on) {
  const day = toDateString(on);
  let total = 0;
  let currentSeen = false;
  for (const i of loan.installments) {
    total += penaltyDue(i) + principalDue(i);
    if (i.dueOn <= day || !currentSeen) total += interestDue(i);
    if (i.dueOn > day) currentSeen = true;
  }
  return total;
}

/** Pay the settlement quote and close the loan; interest for later months is written off the schedule. */
export function settle(state, loanId, on, method = 'mpesa', reference = null) {
  const loan = loanOf(state, loanId);
  if (!isOutstanding(loan.status)) throw new LoanRuleViolation('This loan is not open.');
  const quote = settlementQuote(loan, on);
  const day = toDateString(on);
  let currentSeen = false;
  for (const i of loan.installments) {
    if (!(i.dueOn <= day || !currentSeen)) i.interestCents = i.interestPaid;
    if (i.dueOn > day) currentSeen = true;
  }
  return applyPayment(state, loan, quote, on, method, reference, true);
}

/** Add a one-off penalty to every unpaid instalment past due. Each instalment is penalised once. */
export function applyOverduePenalties(state, today) {
  const day = toDateString(today);
  let count = 0;
  for (const loan of state.loans) {
    if (!isOutstanding(loan.status)) continue;
    for (const i of loan.installments) {
      if (!(i.dueOn < day) || i.penaltyAppliedOn !== null) continue;
      const unpaid = interestDue(i) + principalDue(i);
      if (unpaid === 0) continue;
      i.penaltyCents = applyBps(unpaid, state.chama.penaltyBps);
      i.penaltyAppliedOn = day;
      count++;
    }
  }
  return count;
}

/** Flag active loans whose oldest unpaid instalment is more than the default threshold overdue. */
export function flagDefaults(state, today) {
  const day = toDateString(today);
  const threshold = addDays(day, -state.chama.defaultAfterDays);
  const flagged = [];
  for (const loan of state.loans) {
    if (loan.status !== 'active') continue;
    const oldest = nextInstallment(loan);
    if (oldest && oldest.dueOn < threshold) {
      Object.assign(loan, { status: 'defaulted', defaultedOn: day });
      flagged.push(loan);
    }
  }
  return flagged;
}

export function arrears(loan, today) {
  const day = toDateString(today);
  return loan.installments.filter((i) => i.dueOn < day).reduce((s, i) => s + outstanding(i), 0);
}

export function daysOverdue(loan, today) {
  const oldest = nextInstallment(loan);
  const day = toDateString(today);
  return oldest && oldest.dueOn < day ? diffDays(oldest.dueOn, day) : 0;
}
