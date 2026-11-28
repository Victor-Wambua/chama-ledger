// Runs one scenario (see scenarios.json) through the JS port and returns the same
// structure tests/Feature/DemoParityTest.php produces from the real PHP services.
import { createState, freezeEntries } from '../src/domain/state.js';
import { CODE, trialBalance, verify, memberBalances } from '../src/domain/ledger.js';
import { isDomainError } from '../src/domain/errors.js';
import { parseMoney } from '../src/domain/money.js';
import * as contributions from '../src/domain/contributions.js';
import * as loans from '../src/domain/loans.js';
import * as rotation from '../src/domain/rotation.js';
import * as mpesa from '../src/domain/mpesa.js';
import * as prompts from '../src/domain/prompts.js';

const RULE_KEYS = {
  contribution_cents: 'contributionCents', mgr_contribution_cents: 'mgrContributionCents', loan_interest_bps: 'loanBps',
  loan_method: 'loanMethod', loan_limit_multiple: 'loanLimitMultiple', loan_max_term_months: 'loanMaxTermMonths',
  loan_penalty_bps: 'penaltyBps', loan_default_after_days: 'defaultAfterDays', approvals_required: 'approvalsRequired',
  cycle_started_on: 'cycleStartedOn',
};

const typeName = (e) => e.name.replace(/Exception$/, '');

export async function runScenario(sc) {
  const rules = Object.fromEntries(Object.entries(sc.chama).map(([k, v]) => [RULE_KEYS[k], v]));
  const state = createState(rules, sc.members.map((m) => ({ id: m.no, no: m.no, name: m.name, phone: m.phone, role: m.role, joinedOn: m.joined_on, active: m.active })));
  const member = (no) => state.members.find((m) => m.no === no);
  const loanIds = {};
  const results = [];
  const contributionSteps = {};
  const swapIds = [];
  const requests = {};

  for (const [index, s] of sc.steps.entries()) {
    try {
      results.push({ ok: await step(s, index) });
    } catch (e) {
      if (!isDomainError(e)) throw e;
      results.push({ error: { type: typeName(e), message: e.message } });
    }
  }

  async function step(s, index) {
    switch (s.op) {
      case 'contribute': {
        const rows = contributions.recordContribution(state, member(s.member), parseMoney(s.amount), s.date, {
          kind: s.kind ?? 'savings', method: s.method ?? 'cash', reference: s.reference ?? null, period: s.period ?? null,
        });
        contributionSteps[index] = rows[0].id;
        return { splits: rows.map((r) => [r.period, r.amountCents]) };
      }
      case 'voidContribution': contributions.voidContribution(state, contributionSteps[s.ref], s.reason, sc.now); return 'voided';
      case 'available': return loans.availableToBorrow(state, member(s.member));
      case 'loanApply': {
        const loan = loans.apply(state, member(s.member), parseMoney(s.amount), s.term, s.purpose ?? null, s.date);
        loanIds[s.id] = loan.id;
        return { status: loan.status };
      }
      case 'loanDecide': return { status: loans.decide(state, loanIds[s.loan], member(s.official), s.approve).status };
      case 'loanDisburse': return { status: loans.disburse(state, loanIds[s.loan], member(s.treasurer), s.date).status };
      case 'loanRepay': {
        const { allocation } = loans.repay(state, loanIds[s.loan], parseMoney(s.amount), s.date);
        return { penalty: allocation.penalty, interest: allocation.interest, principal: allocation.principal };
      }
      case 'loanSettle': {
        const { repayment } = loans.settle(state, loanIds[s.loan], s.date);
        return { amount: repayment.amountCents, penalty: repayment.penaltyCents, interest: repayment.interestCents, principal: repayment.principalCents };
      }
      case 'loanQuote': return loans.settlementQuote(state.loans.find((l) => l.id === loanIds[s.loan]), s.date);
      case 'loanChecks': {
        const penalised = loans.applyOverduePenalties(state, s.date);
        const flagged = loans.flagDefaults(state, s.date).map((l) => Object.keys(loanIds).find((k) => loanIds[k] === l.id));
        return { penalised, flagged };
      }
      case 'rotationGenerate': return rotation.generate(state, s.firstMonth, s.seed).map((x) => state.members.find((m) => m.id === x.memberId).no);
      case 'payout': {
        const slot = rotation.payout(state, rotation.nextSlot(state)?.id, member(s.treasurer), s.date);
        return { memberNo: state.members.find((m) => m.id === slot.memberId).no, paid: slot.paidCents };
      }
      case 'swapRequest': {
        const mine = state.slots.find((x) => x.memberId === s.a);
        const theirs = state.slots.find((x) => x.memberId === s.b);
        const swap = rotation.requestSwap(state, mine?.id, theirs?.id, member(s.requester), s.reason ?? null);
        swapIds.push(swap.id);
        return { status: swap.status };
      }
      case 'swapDecide': return { status: rotation.decideSwap(state, swapIds[s.index], member(s.chair), s.approve).status };
      case 'import': {
        const imp = await mpesa.importStatement(state, 'statement.csv', s.csv);
        return { total: imp.rowsTotal, new: imp.rowsNew, duplicate: imp.rowsDuplicate, matched: imp.rowsMatched, invalid: imp.rowsInvalid, errors: imp.errors };
      }
      case 'resolve': {
        const tx = mpesa.resolvePayment(state, state.mpesaTx.find((t) => t.receipt === s.receipt).id, member(s.member));
        return { status: tx.status, method: tx.matchMethod };
      }
      case 'ignore': return { status: mpesa.ignorePayment(state, state.mpesaTx.find((t) => t.receipt === s.receipt).id, s.reason).status };
      case 'suggest': return mpesa.suggestMembers(state, s.name).map((x) => [x.member.no, x.score]);
      case 'match': {
        const r = mpesa.matchMember(state, s.phone, s.ref);
        return { member: r.member?.no ?? null, method: r.method, note: r.note };
      }
      case 'promptOpen': {
        const r = prompts.openRequest(state, member(s.member), parseMoney(s.amount), s.period ?? null);
        requests[s.id] = r.id;
        return { status: r.status };
      }
      case 'promptPay': {
        const r = state.paymentRequests.find((x) => x.id === requests[s.request]);
        const p = s.payment;
        const out = prompts.applyPayment(state, r.id, {
          id: p.id, reference: p.reference ?? r.reference, amountKes: p.amountKes ?? r.amountCents / 100, status: p.status,
          receipt: p.receipt ?? null, phoneMasked: '2547****001', flags: p.flags ?? [], updatedAt: p.updatedAt ?? '2026-03-10T09:00:20.000Z',
        });
        return { kind: out.kind, reason: out.reason, splits: out.splits, status: r.status };
      }
      case 'promptDismiss': return { status: prompts.dismissRequest(state, requests[s.request], s.reason).status };
      default: throw new Error(`Unknown op ${s.op}`);
    }
  }

  freezeEntries(state);
  return { steps: results, final: snapshot(state) };
}

function snapshot(state) {
  const no = (id) => (id === null ? null : state.members.find((m) => m.id === id).no);
  const ordinal = new Map(state.entries.map((e, i) => [e.id, i + 1]));
  const byNo = (map) => Object.fromEntries([...map].map(([id, v]) => [String(no(id)), v]).sort((a, b) => Number(a[0]) - Number(b[0])));
  const tb = trialBalance(state);
  return {
    trial: tb.rows.map((r) => [r.code, r.debit, r.credit]),
    balanced: tb.isBalanced,
    verify: verify(state),
    journal: state.entries.map((e) => ({
      date: e.date,
      description: e.description.replace(/#(\d+)/g, (_, id) => `#${ordinal.get(Number(id))}`),
      reverses: e.reversesEntryId === null ? null : ordinal.get(e.reversesEntryId),
      lines: e.lines.map((l) => [l.account, no(l.memberId), l.debit, l.credit, l.memo]),
    })),
    savings: byNo(memberBalances(state, CODE.savings)),
    loansReceivable: byNo(memberBalances(state, CODE.loans)),
    pot: byNo(memberBalances(state, CODE.pot)),
    loans: state.loans.map((l) => ({
      member: no(l.memberId), status: l.status, principal: l.principalCents, method: l.method, term: l.termMonths,
      approvals: l.approvals.map((a) => [no(a.memberId), a.decision]),
      installments: l.installments.map((i) => [i.number, i.dueOn, i.principalCents, i.interestCents, i.penaltyCents, i.principalPaid, i.interestPaid, i.penaltyPaid]),
      repayments: l.repayments.map((r) => [r.amountCents, r.penaltyCents, r.interestCents, r.principalCents, r.isSettlement]),
    })),
    slots: state.slots.map((s) => [s.position, no(s.memberId), s.payoutMonth, s.status, s.paidCents]),
    swaps: state.swaps.map((s) => [s.status, no(s.requestedBy)]),
    mpesa: state.mpesaTx.map((t) => [t.receipt, t.status, t.matchMethod, no(t.memberId), t.amountCents, t.note]),
    contributions: state.contributions.map((c) => [no(c.memberId), c.kind, c.period, c.amountCents, c.voidedAt !== null]),
    paymentRequests: (state.paymentRequests ?? []).map((r) => [no(r.memberId), r.amountCents, r.period, r.status, r.receipt, r.reviewReason]),
  };
}
