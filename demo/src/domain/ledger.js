// Port of App\Ledger: the only way money moves. Every business action ends in post().
// Entries are never edited or deleted; mistakes are fixed by reversing entries.
import { LedgerError } from './errors.js';
import { format } from './money.js';

export const CODE = {
  cash: '1000', loans: '1100', fines: '1200', savings: '2000', pot: '2100',
  unidentified: '2900', interestIncome: '4000', fineIncome: '4100', expenses: '5000',
};

export const ACCOUNTS = [
  { code: '1000', name: 'Cash and M-Pesa', type: 'asset' },
  { code: '1100', name: 'Loans receivable', type: 'asset' },
  { code: '1200', name: 'Fines receivable', type: 'asset' },
  { code: '2000', name: 'Member savings', type: 'liability' },
  { code: '2100', name: 'Merry-go-round pot', type: 'liability' },
  { code: '2900', name: 'Unidentified receipts', type: 'liability' },
  { code: '4000', name: 'Loan interest income', type: 'income' },
  { code: '4100', name: 'Fines and penalties income', type: 'income' },
  { code: '5000', name: 'Group expenses', type: 'expense' },
];

const ACCOUNT = Object.fromEntries(ACCOUNTS.map((a) => [a.code, a]));
export const accountName = (code) => ACCOUNT[code]?.name ?? code;
const isDebitNormal = (code) => ACCOUNT[code].type === 'asset' || ACCOUNT[code].type === 'expense';

export const debit = (account, cents, memberId = null, memo = null) => ({ account, debit: cents, credit: 0, memberId, memo });
export const credit = (account, cents, memberId = null, memo = null) => ({ account, debit: 0, credit: cents, memberId, memo });
const swapped = (l) => ({ ...l, debit: l.credit, credit: l.debit });

const freezeEntry = (e) => { e.lines.forEach(Object.freeze); Object.freeze(e.lines); return Object.freeze(e); };

/** Write one balanced entry. Throws before storing anything if the lines do not balance. */
export function post(state, date, description, lines, source = null) {
  assertPostable(state, lines);
  return write(state, date, description, lines, source, null);
}

function write(state, date, description, lines, source, reversesEntryId) {
  const entry = freezeEntry({
    id: state.seq.entry++,
    date: String(date).slice(0, 10),
    description,
    sourceType: source?.type ?? null,
    sourceId: source?.id ?? null,
    reversesEntryId,
    lines: lines.map((l) => ({ account: l.account, memberId: l.memberId ?? null, debit: l.debit, credit: l.credit, memo: l.memo ?? null })),
  });
  state.entries.push(entry);
  return entry;
}

function assertPostable(state, lines) {
  if (lines.length < 2) throw new LedgerError('An entry needs at least two lines.');
  let debits = 0;
  let credits = 0;
  for (const line of lines) {
    const amount = line.debit + line.credit;
    if (line.debit < 0 || line.credit < 0 || !(amount > 0) || (line.debit > 0 && line.credit > 0)) {
      throw new LedgerError('Each line must be a single positive debit or credit.');
    }
    debits += line.debit;
    credits += line.credit;
    if (line.memberId !== null && line.memberId !== undefined && !state.members.some((m) => m.id === line.memberId)) {
      throw new LedgerError('A line refers to a member of another chama.');
    }
  }
  if (debits !== credits) throw new LedgerError(`Entry does not balance: debits ${format(debits)} vs credits ${format(credits)}.`);
}

/** Undo an entry by posting its mirror image. Once only; a reversal cannot be reversed. */
export function reverse(state, entryId, reason, date) {
  const entry = state.entries.find((e) => e.id === entryId);
  if (!entry) throw new LedgerError('No such entry.');
  if (entry.reversesEntryId !== null) throw new LedgerError('A reversal entry cannot itself be reversed; post a new entry instead.');
  if (state.entries.some((e) => e.reversesEntryId === entry.id)) throw new LedgerError('This entry has already been reversed.');
  return write(
    state, date, `Reversal of #${entry.id}: ${reason}`, entry.lines.map(swapped),
    entry.sourceType === null ? null : { type: entry.sourceType, id: entry.sourceId }, entry.id,
  );
}

function* lines(state, asOf) {
  for (const e of state.entries) {
    if (asOf && e.date > asOf) continue;
    for (const l of e.lines) yield l;
  }
}

/** Balance of one account in its normal direction, optionally for one member and as at a date. */
export function balance(state, code, memberId = null, asOf = null) {
  let net = 0;
  for (const l of lines(state, asOf)) {
    if (l.account !== code) continue;
    if (memberId !== null && l.memberId !== memberId) continue;
    net += l.debit - l.credit;
  }
  return isDebitNormal(code) ? net : -net;
}

/** Per-member balance of a sub-ledger account. Returns a Map of member id to cents. */
export function memberBalances(state, code, asOf = null) {
  const out = new Map();
  for (const l of lines(state, asOf)) {
    if (l.account !== code || l.memberId === null) continue;
    out.set(l.memberId, (out.get(l.memberId) ?? 0) + l.debit - l.credit);
  }
  const sign = isDebitNormal(code) ? 1 : -1;
  for (const [k, v] of out) out.set(k, sign * v);
  return out;
}

export function trialBalance(state, asOf = null) {
  const net = new Map();
  for (const l of lines(state, asOf)) net.set(l.account, (net.get(l.account) ?? 0) + l.debit - l.credit);
  const rows = ACCOUNTS.map((a) => {
    const n = net.get(a.code) ?? 0;
    return { code: a.code, name: a.name, type: a.type, debit: Math.max(n, 0), credit: Math.max(-n, 0) };
  });
  const totalDebits = rows.reduce((s, r) => s + r.debit, 0);
  const totalCredits = rows.reduce((s, r) => s + r.credit, 0);
  return { rows, totalDebits, totalCredits, isBalanced: totalDebits === totalCredits };
}

/** Audit the whole book. An empty list means every entry balances. */
export function verify(state) {
  const problems = [];
  for (const e of state.entries) {
    const d = e.lines.reduce((s, l) => s + l.debit, 0);
    const c = e.lines.reduce((s, l) => s + l.credit, 0);
    if (d !== c) problems.push(`Entry #${e.id} is unbalanced: debits ${d}, credits ${c}.`);
  }
  if (!trialBalance(state).isBalanced) problems.push('The trial balance does not net to zero.');
  return problems;
}
