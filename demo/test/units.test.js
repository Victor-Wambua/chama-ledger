import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { join, relative } from 'node:path';
import { buildSeed, sampleStatement } from '../src/seed.js';
import { trialBalance, verify } from '../src/domain/ledger.js';
import { importStatement } from '../src/domain/mpesa.js';

const root = fileURLToPath(new URL('..', import.meta.url));

test('the seed builds on any day of the year and always balances', async () => {
  for (const today of ['2026-11-27', '2026-03-03', '2026-01-31', '2026-12-31', '2027-02-28', '2028-02-29']) {
    const s = await buildSeed(today);
    assert.equal(trialBalance(s).isBalanced, true, today);
    assert.deepEqual(verify(s), [], today);
    assert.equal(s.loans.length, 5);
    assert.equal(s.mpesaTx.filter((t) => t.status === 'unmatched').length, 3, today);
    assert.equal(s.mpesaTx.length, 8, today);
  }
});

test('the sample statement: 7 new payments, 1 duplicate of a seeded receipt, 2 unreadable lines; a second import adds nothing', async () => {
  const s = await buildSeed('2026-11-27');
  const csv = sampleStatement('2026-11-27');
  const first = await importStatement(s, 'sample.csv', csv);
  assert.deepEqual([first.rowsNew, first.rowsDuplicate, first.rowsInvalid], [7, 1, 2]);
  const second = await importStatement(s, 'sample.csv', csv);
  assert.deepEqual([second.rowsNew, second.rowsDuplicate], [0, 8]);
  assert.equal(trialBalance(s).isBalanced, true);
});

test('the offline cache lists every file the page loads', () => {
  const sw = readFileSync(join(root, 'sw.js'), 'utf8');
  const walk = (dir) => readdirSync(dir).flatMap((f) => (statSync(join(dir, f)).isDirectory() ? walk(join(dir, f)) : [join(dir, f)]));
  for (const f of walk(join(root, 'src'))) assert.ok(sw.includes(`'${relative(root, f)}'`), `${relative(root, f)} missing from sw.js`);
});

test('the only network code is the gateway client, and the only hosts are the two gateways and the repository', () => {
  const walk = (dir) => readdirSync(dir).flatMap((f) => (statSync(join(dir, f)).isDirectory() ? walk(join(dir, f)) : [join(dir, f)]));
  const allowed = ['https://github.com/Victor-Wambua/', 'https://mpesa-gateway.victorwambua004.workers.dev', 'https://gateway-sbx.victorwambua004.workers.dev', 'http://www.w3.org/', 'http://localhost'];
  for (const f of [...walk(join(root, 'src')), join(root, 'index.html'), join(root, 'styles.css')]) {
    const text = readFileSync(f, 'utf8');
    const rel = relative(root, f);
    if (rel !== join('src', 'gateway', 'client.js')) assert.ok(!/\bfetch\(|XMLHttpRequest|sendBeacon|WebSocket/.test(text), `${rel} makes a network call`);
    const externals = (text.match(/https?:\/\/[^\s"'`)<]+/g) ?? []).filter((u) => !allowed.some((a) => u.startsWith(a)));
    assert.deepEqual(externals, [], `${rel} references external hosts`);
  }
});
