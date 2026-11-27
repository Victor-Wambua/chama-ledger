// PHP's mt_srand() / mt_rand(min, max): MT19937 with PHP's range reduction.
// The rotation draw uses it, so the same seed gives the same order as the PHP app.

export class PhpMt {
  constructor(seed) {
    this.state = new Uint32Array(624);
    this.index = 624;
    this.state[0] = seed >>> 0;
    for (let i = 1; i < 624; i++) {
      const prev = this.state[i - 1] ^ (this.state[i - 1] >>> 30);
      this.state[i] = (Math.imul(1812433253, prev) + i) >>> 0;
    }
  }

  reload() {
    const s = this.state;
    const twist = (m, u, v) => (m ^ (((u & 0x80000000) | (v & 0x7fffffff)) >>> 1) ^ (-(v & 1) & 0x9908b0df)) >>> 0;
    let i = 0;
    for (; i < 624 - 397; i++) s[i] = twist(s[i + 397], s[i], s[i + 1]);
    for (; i < 623; i++) s[i] = twist(s[i + 397 - 624], s[i], s[i + 1]);
    s[623] = twist(s[396], s[623], s[0]);
    this.index = 0;
  }

  next32() {
    if (this.index >= 624) this.reload();
    let y = this.state[this.index++];
    y ^= y >>> 11;
    y ^= (y << 7) & 0x9d2c5680;
    y ^= (y << 15) & 0xefc60000;
    y ^= y >>> 18;
    return y >>> 0;
  }

  /** mt_rand($min, $max) for a range that fits in 32 bits. */
  range(min, max) {
    const umax = max - min;
    let result = this.next32();
    if (umax === 0xffffffff) return min + result;
    const n = umax + 1;
    if ((n & (n - 1)) === 0) return min + (result & (n - 1));
    const limit = 0xffffffff - (0xffffffff % n) - 1;
    while (result > limit) result = this.next32();
    return min + (result % n);
  }
}

/** Fisher-Yates driven by the seeded generator, exactly as RotationService::shuffled does. */
export function seededShuffle(items, seed) {
  const a = items.slice();
  const mt = new PhpMt(seed);
  for (let i = a.length - 1; i > 0; i--) {
    const j = mt.range(0, i);
    [a[i], a[j]] = [a[j], a[i]];
  }
  return a;
}
