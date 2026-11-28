// The whole book as plain JSON: easy to keep in localStorage, easy to reset.
import { ACCOUNTS } from './ledger.js';

export const RULES_DEFAULT = {
  name: "Tumaini Women's Chama",
  contributionCents: 150_000,
  mgrContributionCents: 50_000,
  dueDay: 10,
  fineGraceDays: 5,
  loanBps: 500,
  loanMethod: 'flat',
  loanLimitMultiple: 3,
  loanMaxTermMonths: 12,
  penaltyBps: 500,
  defaultAfterDays: 90,
  approvalsRequired: 2,
  cycleStartedOn: '2026-01-01',
};

export function createState(rules = {}, members = []) {
  return {
    v: 1,
    chama: { ...RULES_DEFAULT, ...rules },
    members: members.map((m) => ({ active: true, role: 'member', joinedOn: (rules.cycleStartedOn ?? RULES_DEFAULT.cycleStartedOn), ...m })),
    entries: [], contributions: [], loans: [], slots: [], swaps: [], mpesaTx: [], imports: [], paymentRequests: [], sandboxTests: [],
    seq: { entry: 1, contribution: 1, loan: 1, installment: 1, repayment: 1, slot: 1, swap: 1, import: 1, mpesa: 1, paymentRequest: 1 },
  };
}

export const freezeEntries = (state) => {
  for (const e of state.entries) { e.lines.forEach(Object.freeze); Object.freeze(e.lines); Object.freeze(e); }
  return state;
};

export const accountCodes = ACCOUNTS.map((a) => a.code);
