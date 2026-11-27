// Pieces several views share: flash messages, amount parsing, month status, the form runner.
import { store } from '../store.js';
import { parseMoney } from '../domain/money.js';
import { InvalidInput } from '../domain/errors.js';
import { periodRange, addDays, periodOf } from '../domain/dates.js';
import { expected } from '../domain/contributions.js';
import { esc, setFieldError, clearErrors, formError } from './dom.js';

export function flash(message, kind = 'ok') {
  const el = document.getElementById('flash');
  if (!el) return;
  flash.lastAt = Date.now();
  const label = { ok: 'Done.', error: 'Not allowed.', info: 'Note.' }[kind];
  el.innerHTML = message ? `<p class="msg ${kind === 'ok' ? '' : kind}"><b>${label}</b> ${message}</p>` : '';
}

/** Parse a shillings amount typed by a person. Returns cents, or null after marking the field. */
export function readAmount(form, id, { required = true } = {}) {
  const raw = form.querySelector(`#${id}`).value.trim();
  if (raw === '') {
    if (!required) return 0;
    setFieldError(form, id, 'Enter an amount in shillings, for example 1500 or 1,500.50.');
    return null;
  }
  try {
    const cents = parseMoney(raw);
    if (cents <= 0) { setFieldError(form, id, 'The amount must be more than zero.'); return null; }
    return cents;
  } catch (e) {
    if (!(e instanceof InvalidInput)) throw e;
    setFieldError(form, id, 'Use shillings with at most two decimals, for example 1500 or 1,500.50.');
    return null;
  }
}

export function readDate(form, id) {
  const v = form.querySelector(`#${id}`).value;
  if (!/^\d{4}-\d{2}-\d{2}$/.test(v)) { setFieldError(form, id, 'Choose a date.'); return null; }
  return v;
}

/**
 * Run a domain action from a form. Rule violations appear in the form's error slot;
 * success becomes a flash message and the view re-renders.
 */
export async function submitAction(form, fn, success) {
  clearErrors(form);
  const r = await store.run(fn);
  if (!r.ok) { formError(form, r.error); return r; }
  flash(typeof success === 'function' ? success(r.value) : success);
  return r;
}

/** A message for actions that are buttons, not forms. */
export async function buttonAction(fn, success) {
  const r = await store.run(fn);
  if (!r.ok) { flash(esc(r.error), 'error'); return r; }
  flash(typeof success === 'function' ? success(r.value) : success);
  return r;
}

/** Month cells for the "who has paid" table. */
export function monthCells(state, member, periods, today) {
  const paid = new Map();
  for (const c of state.contributions) {
    if (c.voidedAt || c.memberId !== member.id || c.kind !== 'savings') continue;
    paid.set(c.period, (paid.get(c.period) ?? 0) + c.amountCents);
  }
  return periods.map((p) => {
    const exp = expected(state, member, p);
    const got = paid.get(p) ?? 0;
    const graceEnds = addDays(`${p}-${String(Math.min(state.chama.dueDay, 28)).padStart(2, '0')}`, state.chama.fineGraceDays);
    let st;
    if (exp === 0) st = 'none';
    else if (got >= exp) st = 'paid';
    else if (got > 0) st = 'part';
    else if (today <= graceEnds) st = 'due';
    else st = 'missed';
    return { period: p, state: st, paid: got, expected: exp };
  });
}

export const lastPeriods = (today, n) => periodRange(addDaysMonths(today, -(n - 1)), today);
function addDaysMonths(date, months) {
  const { y, m, d } = { y: +date.slice(0, 4), m: +date.slice(5, 7), d: +date.slice(8, 10) };
  const total = y * 12 + (m - 1) + months;
  const ny = Math.floor(total / 12);
  return `${ny}-${String(total - ny * 12 + 1).padStart(2, '0')}-${String(Math.min(d, 28)).padStart(2, '0')}`;
}
export { periodOf };
