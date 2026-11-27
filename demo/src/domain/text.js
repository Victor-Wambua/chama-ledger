// PHP's similar_text(), byte for byte, so name suggestions match the PHP app.
const enc = new TextEncoder();

function sim(a, b) {
  if (a.length === 0 || b.length === 0) return 0;
  let max = 0; let pos1 = 0; let pos2 = 0;
  for (let p = 0; p < a.length; p++) {
    for (let q = 0; q < b.length; q++) {
      let l = 0;
      while (p + l < a.length && q + l < b.length && a[p + l] === b[q + l]) l++;
      if (l > max) { max = l; pos1 = p; pos2 = q; }
    }
  }
  if (max === 0) return 0;
  let sum = max;
  if (pos1 > 0 && pos2 > 0) sum += sim(a.slice(0, pos1), b.slice(0, pos2));
  if (pos1 + max < a.length && pos2 + max < b.length) sum += sim(a.slice(pos1 + max), b.slice(pos2 + max));
  return sum;
}

/** The percentage similar_text() reports (0 to 100, not rounded). */
export function similarPercent(s1, s2) {
  const a = enc.encode(s1);
  const b = enc.encode(s2);
  if (a.length + b.length === 0) return 0;
  return (sim(a, b) * 2 * 100) / (a.length + b.length);
}
