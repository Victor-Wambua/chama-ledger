// Runs the JS port against vectors.json, which tests/Feature/DemoParityTest.php generates
// from the real PHP services. A mismatch means the port has drifted from the PHP code.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import { parseMoney, format, bps, roundedDivide, split, allocate } from '../src/domain/money.js';
import { normalisePhone, displayPhone } from '../src/domain/phone.js';
import { generateSchedule } from '../src/domain/loans.js';
import { parseStatement } from '../src/domain/mpesa.js';
import { similarPercent } from '../src/domain/text.js';
import { seededShuffle } from '../src/domain/mt.js';
import { InvalidInput } from '../src/domain/errors.js';
import { runScenario } from './runner.js';

const here = dirname(fileURLToPath(import.meta.url));
const vectors = JSON.parse(readFileSync(join(here, 'vectors.json'), 'utf8'));
const scenarios = JSON.parse(readFileSync(join(here, 'scenarios.json'), 'utf8'));

test('Money.parse', () => {
  for (const [input, cents, message] of vectors.money.parse) {
    if (cents === null) assert.throws(() => parseMoney(input), (e) => e instanceof InvalidInput && e.message === message, input);
    else assert.equal(parseMoney(input), cents, input);
  }
});

test('Money.format, bps, roundedDivide, split, allocate', () => {
  for (const [c, withCurrency, plain] of vectors.money.format) {
    assert.equal(format(c), withCurrency);
    assert.equal(format(c, false), plain);
  }
  for (const [c, b, out] of vectors.money.bps) assert.equal(bps(c, b), out, `${c} @ ${b}`);
  for (const [n, d, out] of vectors.money.rounded) assert.equal(roundedDivide(n, d), out, `${n}/${d}`);
  for (const [c, p, out] of vectors.money.split) assert.deepEqual(split(c, p), out, `split ${c}/${p}`);
  assert.ok(vectors.money.allocate.length > 250);
  for (const [c, r, out] of vectors.money.allocate) assert.deepEqual(allocate(c, r), out, `allocate ${c} ${r}`);
});

test('Phone normalise and display', () => {
  for (const [raw, normal, shown] of vectors.phone) {
    assert.equal(normalisePhone(raw), normal, String(raw));
    assert.equal(displayPhone(normal), shown);
  }
});

test('loan schedules: hand-computed fixtures and 400 random loans, cent for cent', () => {
  assert.ok(vectors.schedule.length > 400);
  for (const v of vectors.schedule) {
    const rows = generateSchedule(v.principal, v.method, v.bps, v.months, v.on).map((r) => [r.number, r.dueOn, r.principal, r.interest]);
    assert.deepEqual(rows, v.rows, JSON.stringify({ ...v, rows: undefined }));
  }
});

test('statement parser: rows, errors and line numbers', () => {
  for (const v of vectors.parser) {
    if (v.error !== undefined) {
      assert.throws(() => parseStatement(v.csv), (e) => e instanceof InvalidInput && e.message === v.error, v.csv);
      continue;
    }
    const p = parseStatement(v.csv);
    const rows = p.rows.map((r) => [r.line, r.receipt, r.paidAt, r.amount, r.phone, r.accountRef, r.payerName]);
    assert.deepEqual(rows, v.rows, v.csv);
    assert.deepEqual(p.errors, v.errors, v.csv);
    assert.equal(p.totalLines, v.total);
  }
});

test('similar_text matches PHP', () => {
  for (const [a, b, percent] of vectors.similar) {
    assert.equal(Math.round(similarPercent(a, b) * 1e6) / 1e6, percent, `${a} | ${b}`);
  }
});

test('seeded rotation draw matches PHP mt_srand / mt_rand', () => {
  for (const v of vectors.shuffle) {
    const order = seededShuffle(Array.from({ length: v.n }, (_, i) => i + 1), v.seed);
    assert.deepEqual(order, v.order, `n=${v.n} seed=${v.seed}`);
  }
});

for (const sc of scenarios) {
  test(`scenario: ${sc.name}`, async () => {
    const expected = vectors.scenarios.find((s) => s.name === sc.name).result;
    const actual = JSON.parse(JSON.stringify(await runScenario(sc)));
    assert.deepEqual(actual.steps, expected.steps);
    for (const key of Object.keys(expected.final)) assert.deepEqual(actual.final[key], expected.final[key], `final.${key}`);
    assert.equal(actual.final.balanced, true);
    assert.deepEqual(actual.final.verify, []);
  });
}
