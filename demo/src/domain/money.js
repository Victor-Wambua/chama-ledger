// Money is an integer number of cents everywhere. Port of App\Support\Money.
import { InvalidInput } from './errors.js';

const assertInt = (n) => {
  if (!Number.isSafeInteger(n)) throw new RangeError('Money amount overflowed.');
  return n;
};

export const kes = (shillings) => assertInt(shillings * 100);

/** Parse "1500", "1,500.5" or "KES 1,500.50". Sub-cent precision is an error. */
export function parseMoney(input) {
  const replaced = ['KES', 'KSH', 'KSHS'].reduce((s, w) => s.replace(new RegExp(w, 'gi'), ''), String(input));
  const clean = replaced.trim().replace(/[, ]/g, '');
  const m = /^(-)?(\d+)(?:\.(\d{1,2}))?$/.exec(clean);
  if (!m) throw new InvalidInput(`Not a valid amount: "${input}"`);
  const cents = assertInt(Number(m[2]) * 100 + Number((m[3] ?? '').padEnd(2, '0')));
  return m[1] === '-' ? -cents : cents;
}

/** Integer division, rounding half away from zero. */
export function roundedDivide(numerator, denominator) {
  if (denominator === 0) throw new InvalidInput('Division by zero.');
  const sign = (numerator < 0) === (denominator < 0) ? 1 : -1;
  const n = Math.abs(numerator);
  const d = Math.abs(denominator);
  return sign * Math.trunc((2 * n + d) / (2 * d));
}

/** Apply a rate in basis points (1 bp = 0.01%). */
export const bps = (cents, basisPoints) => roundedDivide(assertInt(cents * basisPoints), 10_000);

/** Equal shares; the last absorbs the remainder, so they add back to the total. */
export function split(cents, parts) {
  if (parts < 1) throw new InvalidInput('Cannot split into fewer than one part.');
  const share = Math.trunc(cents / parts);
  const shares = new Array(parts).fill(share);
  shares[parts - 1] = cents - share * (parts - 1);
  return shares;
}

/** Largest-remainder allocation in proportion to `ratios`. */
export function allocate(cents, ratios) {
  const total = ratios.reduce((a, b) => a + b, 0);
  if (cents < 0) throw new InvalidInput('Only non-negative amounts can be allocated.');
  if (ratios.length === 0 || total <= 0 || Math.min(...ratios) < 0) {
    throw new InvalidInput('Ratios must be non-negative and sum to more than zero.');
  }
  const parts = [];
  const remainders = [];
  let allocated = 0;
  ratios.forEach((ratio, i) => {
    const product = cents * ratio;
    parts[i] = Math.trunc(product / total);
    remainders[i] = product % total;
    allocated += parts[i];
  });
  let left = cents - allocated;
  const order = remainders.map((r, i) => [r, i]).sort((a, b) => b[0] - a[0] || a[1] - b[1]);
  for (const [, i] of order) {
    if (left <= 0) break;
    parts[i] += 1;
    left -= 1;
  }
  return parts;
}

/** "KES 1,500.00", or "-KES 20.00". */
export function format(cents, withCurrency = true) {
  const abs = Math.abs(cents);
  const whole = Math.trunc(abs / 100).toLocaleString('en-US');
  const text = `${withCurrency ? 'KES ' : ''}${whole}.${String(abs % 100).padStart(2, '0')}`;
  return cents < 0 ? `-${text}` : text;
}

/** Same, without the currency and without decimals when they are zero. For dense tables. */
export function formatShort(cents) {
  const abs = Math.abs(cents);
  const whole = Math.trunc(abs / 100).toLocaleString('en-US');
  const frac = abs % 100;
  const text = frac === 0 ? whole : `${whole}.${String(frac).padStart(2, '0')}`;
  return cents < 0 ? `-${text}` : text;
}
