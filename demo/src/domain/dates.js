// Calendar arithmetic on "YYYY-MM-DD" strings, in UTC so the host time zone
// never matters. Mirrors the Carbon calls the PHP code uses.

const pad = (n, w = 2) => String(n).padStart(w, '0');

export function parts(date) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(date);
  if (!m) throw new Error(`Bad date: ${date}`);
  return { y: +m[1], m: +m[2], d: +m[3] };
}

export const daysInMonth = (y, m) => new Date(Date.UTC(y, m, 0)).getUTCDate();

export const toDateString = (value) => String(value).slice(0, 10);

const fromUtc = (ms) => {
  const t = new Date(ms);
  return `${pad(t.getUTCFullYear(), 4)}-${pad(t.getUTCMonth() + 1)}-${pad(t.getUTCDate())}`;
};
const toUtc = (date) => { const { y, m, d } = parts(date); return Date.UTC(y, m - 1, d); };

/** Carbon::addMonthsNoOverflow: Jan 31 + 1 month is Feb 28. */
export function addMonthsNoOverflow(date, n) {
  const { y, m, d } = parts(date);
  const total = y * 12 + (m - 1) + n;
  const ny = Math.floor(total / 12);
  const nm = total - ny * 12 + 1;
  return `${pad(ny, 4)}-${pad(nm)}-${pad(Math.min(d, daysInMonth(ny, nm)))}`;
}

export const addDays = (date, n) => fromUtc(toUtc(date) + n * 86_400_000);
export const diffDays = (from, to) => Math.round((toUtc(to) - toUtc(from)) / 86_400_000);
export const startOfMonth = (date) => `${toDateString(date).slice(0, 7)}-01`;
export const periodOf = (date) => toDateString(date).slice(0, 7);
export const endOfMonth = (date) => { const { y, m } = parts(date); return `${pad(y, 4)}-${pad(m)}-${pad(daysInMonth(y, m))}`; };

/** Inclusive list of "YYYY-MM" from the month of `from` to the month of `to`. */
export function periodRange(from, to) {
  const out = [];
  let cursor = startOfMonth(from);
  const end = startOfMonth(to);
  while (cursor <= end) {
    out.push(periodOf(cursor));
    cursor = addMonthsNoOverflow(cursor, 1);
  }
  return out;
}

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const MONTHS_LONG = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
export const periodLabel = (p) => `${MONTHS[+p.slice(5, 7) - 1]} ${p.slice(0, 4)}`;
export const periodShort = (p) => MONTHS[+p.slice(5, 7) - 1];
export const periodLong = (p) => `${MONTHS_LONG[+p.slice(5, 7) - 1]} ${p.slice(0, 4)}`;
export const dateLabel = (date) => { const { y, m, d } = parts(date); return `${d} ${MONTHS[m - 1]} ${y}`; };

/** Strict parse of one statement date. Returns "YYYY-MM-DD HH:MM:SS" or null. */
export function parseStatementDate(value) {
  const iso = /^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}):(\d{2})(?::(\d{2}))?)?$/.exec(value);
  const dmy = /^(\d{2})\/(\d{2})\/(\d{4})(?: (\d{2}):(\d{2})(?::(\d{2}))?)?$/.exec(value);
  let y; let mo; let d; let h; let mi; let s;
  if (iso) { [, y, mo, d, h, mi, s] = iso; } else if (dmy) { [, d, mo, y, h, mi, s] = dmy; } else { return null; }
  [y, mo, d] = [+y, +mo, +d];
  [h, mi, s] = [+(h ?? 0), +(mi ?? 0), +(s ?? 0)];
  if (mo < 1 || mo > 12 || d < 1 || d > daysInMonth(y, mo) || h > 23 || mi > 59 || s > 59) return null;
  return `${pad(y, 4)}-${pad(mo)}-${pad(d)} ${pad(h)}:${pad(mi)}:${pad(s)}`;
}
