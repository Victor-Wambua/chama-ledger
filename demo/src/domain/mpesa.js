// Port of App\Mpesa: the statement parser, the member matcher and the idempotent import.
import { InvalidInput, LedgerError } from './errors.js';
import { CODE, post, debit, credit } from './ledger.js';
import { recordContribution } from './contributions.js';
import { normalisePhone } from './phone.js';
import { parseMoney } from './money.js';
import { parseStatementDate } from './dates.js';
import { similarPercent } from './text.js';

export const MAX_ROWS = 5_000;
const REQUIRED = ['receipt', 'date', 'amount'];

/** RFC 4180 style records, as PHP's fgetcsv reads them: quoted fields, doubled quotes, newlines inside quotes. */
export function csvRecords(text) {
  const records = [];
  let row = []; let field = ''; let inQuotes = false; let sawAny = false;
  const endField = () => { row.push(field); field = ''; };
  const endRecord = () => {
    endField();
    records.push(row.length === 1 && row[0] === '' ? [null] : row);
    row = []; sawAny = false;
  };
  for (let i = 0; i < text.length; i++) {
    const ch = text[i];
    if (inQuotes) {
      if (ch === '"') {
        if (text[i + 1] === '"') { field += '"'; i++; } else inQuotes = false;
      } else field += ch;
      continue;
    }
    if (ch === '"' && field === '') { inQuotes = true; sawAny = true; } else if (ch === ',') { endField(); sawAny = true; } else if (ch === '\r' && text[i + 1] === '\n') {
      i++;
      endRecord();
    } else if (ch === '\n') endRecord();
    else { field += ch; sawAny = true; }
  }
  if (sawAny || field !== '' || row.length > 0) endRecord();
  return records;
}

const clean = (value, max) => {
  const v = String(value ?? '').trim();
  return v === '' ? null : [...v].slice(0, max).join('');
};

/** Reads receipt,date,amount,phone,account_ref,payer_name. Bad lines are reported, never guessed at. */
export function parseStatement(csvIn) {
  const csv = csvIn.replace(/^﻿/, '');
  const records = csvRecords(csv);
  const header = records.shift();
  if (header === undefined || (header.length === 1 && header[0] === null)) throw new InvalidInput('The file is empty.');
  const columns = header.map((h) => String(h ?? '').trim().toLowerCase());
  const missing = REQUIRED.filter((c) => !columns.includes(c));
  if (missing.length > 0) throw new InvalidInput(`Missing column(s): ${missing.join(', ')}. Expected: receipt, date, amount, phone, account_ref, payer_name.`);

  const rows = [];
  const errors = [];
  let line = 1;
  for (const cells0 of records) {
    line++;
    if (cells0.length === 1 && cells0[0] === null) continue;
    if (cells0.map((c) => String(c ?? '').trim()).join('') === '') continue;
    if (line - 1 > MAX_ROWS) throw new InvalidInput(`Too many rows: import at most ${MAX_ROWS} per file.`);
    const cells = cells0.slice();
    while (cells.length < columns.length) cells.push('');
    const row = {};
    columns.forEach((c, i) => { row[c] = cells[i]; });
    try {
      rows.push(parseRow(line, row));
    } catch (e) {
      if (!(e instanceof InvalidInput)) throw e;
      errors.push(`Line ${line}: ${e.message}`);
    }
  }
  return { rows, errors, totalLines: line - 1 };
}

function parseRow(line, row) {
  const receipt = String(row.receipt ?? '').trim().toUpperCase();
  if (!/^[A-Z0-9]{6,20}$/.test(receipt)) throw new InvalidInput('receipt must be 6 to 20 letters or digits.');
  const amount = parseMoney(String(row.amount ?? ''));
  if (!(amount > 0)) throw new InvalidInput('amount must be more than zero.');
  const phone = String(row.phone ?? '').trim();
  const dateText = String(row.date ?? '').trim();
  const paidAt = parseStatementDate(dateText);
  if (paidAt === null) throw new InvalidInput(`date "${dateText}" is not YYYY-MM-DD[ HH:MM[:SS]] or DD/MM/YYYY[ HH:MM[:SS]].`);
  return {
    line, receipt, paidAt, amount,
    phone: phone === '' ? null : (normalisePhone(phone) ?? phone),
    accountRef: clean(row.account_ref, 60),
    payerName: clean(row.payer_name, 120),
  };
}

// ------------------------------------------------------------------ matching

const active = (state) => state.members.filter((m) => m.active);

function byReference(state, ref) {
  const m = /^\s*CHAMA[\s\-_#.:]*0*(\d{1,6})\s*$/i.exec(ref ?? '');
  if (ref === null || ref === undefined || !m) return null;
  return active(state).find((x) => x.no === Number(m[1])) ?? null;
}

/** Whose money is this? Only when the evidence is unambiguous; everything else goes to a person. */
export function matchMember(state, phone, accountRef) {
  const canonical = normalisePhone(phone);
  const byPhone = canonical === null ? [] : active(state).filter((m) => m.phone === canonical);
  const byRef = byReference(state, accountRef);
  if (byPhone.length > 1) return { member: null, method: null, note: 'This phone number belongs to more than one member.' };
  const phoneMember = byPhone[0] ?? null;
  if (phoneMember && byRef && phoneMember.id !== byRef.id) {
    return { member: null, method: null, note: `Phone points to ${phoneMember.name} but the reference points to ${byRef.name}.` };
  }
  if (phoneMember) return { member: phoneMember, method: 'phone', note: null };
  if (byRef) return { member: byRef, method: 'account_ref', note: null };
  return {
    member: null, method: null,
    note: accountRef !== null && accountRef !== undefined && accountRef !== '' ? `No member found for phone or reference "${accountRef}".` : 'No member found for this phone number.',
  };
}

const normaliseName = (name) => name.trim().toLowerCase().split(/\s+/).sort().join(' ');

/** Likely members for a payer name, best first. A hint only; never used to book money. */
export function suggestMembers(state, payerName, limit = 3) {
  if (payerName === null || payerName === undefined || payerName.trim() === '') return [];
  const needle = normaliseName(payerName);
  const scored = [];
  for (const member of active(state)) {
    const percent = similarPercent(needle, normaliseName(member.name));
    if (percent >= 60) scored.push({ member, score: Math.round(percent) });
  }
  scored.sort((a, b) => b.score - a.score);
  return scored.slice(0, limit);
}

// ------------------------------------------------------------------ import

/**
 * Import a statement. Safe to run twice on the same file, or on overlapping files:
 * a receipt number is recorded once. Matched payments become savings contributions;
 * unmatched ones wait in "unidentified receipts" until a person resolves them.
 */
export async function importStatement(state, filename, csv, sha256 = null) {
  const parsed = parseStatement(csv);
  const imp = {
    id: state.seq.import++, filename: String(filename).slice(0, 200), sha256, rowsTotal: parsed.totalLines,
    rowsInvalid: parsed.errors.length, errors: parsed.errors.slice(0, 50), rowsNew: 0, rowsDuplicate: 0, rowsMatched: 0,
  };
  for (const row of parsed.rows) {
    const tx = ingest(state, imp, row);
    if (tx === null) { imp.rowsDuplicate++; continue; }
    imp.rowsNew++;
    if (tx.status === 'matched') imp.rowsMatched++;
  }
  state.imports.push(imp);
  return imp;
}

function ingest(state, imp, row) {
  if (state.mpesaTx.some((t) => t.receipt === row.receipt)) return null;
  const match = matchMember(state, row.phone, row.accountRef);
  const tx = {
    id: state.seq.mpesa++, importId: imp.id, receipt: row.receipt, paidAt: row.paidAt, amountCents: row.amount,
    phone: row.phone, accountRef: row.accountRef, payerName: row.payerName,
    status: match.member ? 'matched' : 'unmatched', matchMethod: match.method, memberId: match.member?.id ?? null,
    note: match.note, receiptEntryId: null,
  };
  if (match.member) {
    const rows = recordContribution(state, match.member, row.amount, row.paidAt, { method: 'mpesa', reference: row.receipt, mpesaTxId: tx.id });
    tx.receiptEntryId = rows[0].entryId;
  } else {
    tx.receiptEntryId = post(state, row.paidAt, `M-Pesa ${row.receipt}: unidentified payment`, [
      debit(CODE.cash, row.amount), credit(CODE.unidentified, row.amount),
    ]).id;
  }
  state.mpesaTx.push(tx);
  return tx;
}

/** A person assigns an unmatched payment to a member: the money moves from unidentified receipts to savings. */
export function resolvePayment(state, txId, member) {
  const tx = state.mpesaTx.find((t) => t.id === txId);
  if (tx.status !== 'unmatched') throw new LedgerError('This payment has already been dealt with.');
  if (!member.active) throw new LedgerError('Choose an active member of this chama.');
  recordContribution(state, member, tx.amountCents, tx.paidAt, { method: 'mpesa', reference: tx.receipt, debitAccount: CODE.unidentified, mpesaTxId: tx.id });
  Object.assign(tx, { status: 'matched', matchMethod: 'manual', memberId: member.id, note: null });
  return tx;
}

/** Set a payment aside. The money stays visible as unidentified. */
export function ignorePayment(state, txId, reason) {
  const tx = state.mpesaTx.find((t) => t.id === txId);
  if (tx.status !== 'unmatched') throw new LedgerError('This payment has already been dealt with.');
  Object.assign(tx, { status: 'ignored', note: reason });
  return tx;
}
