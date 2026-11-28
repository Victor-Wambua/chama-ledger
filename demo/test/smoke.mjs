// Headless-browser smoke test of the demo's key flows. Serves demo/ itself on a free port.
// Playwright comes from the demo's devDependencies; set PLAYWRIGHT_MODULE and CHROME_PATH to use a local copy.
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { extname, join, normalize } from 'node:path';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

const root = fileURLToPath(new URL('..', import.meta.url));
const types = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml' };
const server = createServer(async (req, res) => {
  const p = normalize(new URL(req.url, 'http://x').pathname);
  const file = join(root, p.endsWith('/') ? `${p}index.html` : p);
  try { res.writeHead(200, { 'content-type': types[extname(file)] ?? 'text/plain' }).end(await readFile(file)); } catch { res.writeHead(404).end(); }
});
await new Promise((r) => server.listen(0, r));
const BASE = process.env.DEMO_URL ?? `http://localhost:${server.address().port}/`;
const URL_ = `${BASE}${BASE.includes('?') ? '&' : '?'}today=2026-11-27`;

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE ?? 'playwright');
const browser = await chromium.launch(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : {});
const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
const page = await ctx.newPage();
const problems = [];
page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) problems.push(m.text()); });
page.on('pageerror', (e) => problems.push(e.message));

// A pretend gateway. Every request to either gateway host is answered here: the smoke test never reaches a real one.
const gateway = { calls: [], payments: new Map(), n: 0 };
const MOCK_HOST = 'mpesa-gateway.victorwambua004.workers.dev';
const SBX_HOST = 'gateway-sbx.victorwambua004.workers.dev';
await ctx.route(/^https:\/\/(mpesa-gateway|gateway-sbx)\.victorwambua004\.workers\.dev\//, async (route) => {
  const req = route.request();
  const url = new URL(req.url());
  const cors = { 'access-control-allow-origin': '*', 'access-control-allow-headers': 'authorization, content-type, idempotency-key', 'access-control-allow-methods': 'GET, POST', 'content-type': 'application/json' };
  if (req.method() === 'OPTIONS') return route.fulfill({ status: 204, headers: cors });
  const send = (status, body) => route.fulfill({ status, headers: cors, body: JSON.stringify(body) });
  gateway.calls.push({ host: url.host, method: req.method(), path: url.pathname, headers: req.headers(), body: req.postData() ? JSON.parse(req.postData()) : null });
  const now = new Date().toISOString();
  if (req.method() === 'POST' && url.pathname === '/v1/payments') {
    const body = JSON.parse(req.postData());
    const id = `pay_smoke${++gateway.n}`;
    gateway.payments.set(id, { scenario: body.scenario ?? 'sandbox', polls: 0, amount: body.amount, reference: body.reference });
    return send(202, { data: { id, reference: body.reference, amount: body.amount, currency: 'KES', phone_masked: '2547****000', status: 'pending', created_at: now, updated_at: now, expires_at: now, flags: [] } });
  }
  const m = /^\/v1\/payments\/(pay_smoke\d+)$/.exec(url.pathname);
  if (req.method() === 'GET' && m) {
    const p = gateway.payments.get(m[1]);
    p.polls++;
    const base = { id: m[1], reference: p.reference, amount: p.amount, currency: 'KES', phone_masked: '2547****000', created_at: now, updated_at: now, expires_at: now, flags: [] };
    if (p.polls < 2) return send(200, { data: { ...base, status: 'pending' } });
    if (p.scenario === 'late_success') return send(200, { data: { ...base, status: 'needs_review', mpesa_receipt: 'SMOKELATE1', flags: ['late_success'] } });
    if (p.scenario === 'wrong_pin') return send(200, { data: { ...base, status: 'failed', result_code: 2001, result_desc: 'wrong pin' } });
    return send(200, { data: { ...base, status: 'succeeded', result_code: 0, mpesa_receipt: p.scenario === 'sandbox' ? 'SMOKESBX01' : 'SMOKEPAID1' } });
  }
  return send(404, { error: { code: 'not_found', message: 'no such route in the smoke test' } });
});

const go = async (hash) => { await page.goto(`${URL_}${hash}`); await page.waitForSelector('h1'); };
const flash = () => page.locator('#flash').innerText();
const actAs = (name) => page.selectOption('#actor', { label: name });
let step = 'start';
const check = async (name, fn) => { step = name; await fn(); console.log(`ok  ${name}`); };

try {
  await check('loads with the static-demo banner, one h1 and balanced books', async () => {
    await go('');
    assert.match(await page.locator('.banner').innerText(), /Static demo\. Runs in your browser on invented data/);
    assert.equal(await page.locator('h1').count(), 1);
    assert.match(await page.locator('#check').innerText(), /Books balance/);
    assert.match(await page.title(), /Overview/);
  });

  await check('contribution clears the oldest unpaid month first and the books still balance', async () => {
    await go('#/pay');
    await page.fill('#pay-amount', '2,500');
    await page.click('#pay-form button[type=submit]');
    await page.waitForSelector('#pay-result h3');
    assert.match(await flash(), /Recorded KES 2,500\.00/);
    assert.match(await page.locator('#pay-result').innerText(), /Journal entry #\d+/);
    assert.match(await page.locator('#check').innerText(), /Books balance/);
    await page.fill('#pay-amount', 'twelve');
    await page.click('#pay-form button[type=submit]');
    assert.match(await page.locator('#pay-amount-error').innerText(), /Use shillings/);
  });

  await check('loan: two different officials, treasurer pays out, schedule appears', async () => {
    await go('#/loans');
    await page.selectOption('#loan-member', { label: '15. Jebet Onyango' });
    await page.fill('#loan-amount', '10,000');
    await page.fill('#loan-months', '4');
    assert.match(await page.locator('#loan-preview').innerText(), /Preview: KES 10,000\.00 over 4 months/);
    await page.click('#loan-apply button[type=submit]');
    await page.waitForURL(/#\/loans\/\d+$/);
    await actAs('Achieng Otieno, treasurer');
    await page.click('button[data-do=decide][data-approve="1"]');
    assert.match(await flash(), /needs one more official/);
    await page.click('button[data-do=decide][data-approve="1"]');
    assert.match(await flash(), /already recorded your decision/);
    await actAs('Wanjiru Kamau, chairperson');
    await page.click('button[data-do=decide][data-approve="1"]');
    assert.match(await flash(), /can be paid out/);
    await page.click('button[data-do=disburse]');
    assert.match(await flash(), /Only the treasurer can pay out a loan/);
    await actAs('Achieng Otieno, treasurer');
    await page.click('button[data-do=disburse]');
    assert.match(await flash(), /paid out/);
    assert.equal(await page.locator('table:has(caption:text("Repayment schedule")) tbody tr').count(), 4);
    await page.fill('#repay-amount', '3500');
    await page.click('#repay-form button[type=submit]');
    assert.match(await page.locator('#repay-result').innerText(), /Principal/);
  });

  await check('merry-go-round: short pot refuses, collecting then paying out works', async () => {
    await go('#/rotation');
    await page.click('button[data-do=payout]');
    assert.match(await flash(), /pot is not full yet/);
    await page.click('button[data-do=collect]');
    await page.click('button[data-do=payout]');
    assert.match(await flash(), /Paid KES 12,000\.00 to/);
  });

  await check('M-Pesa: import with matching, import again is idempotent, assign from the queue', async () => {
    await go('#/mpesa');
    await page.click('button[data-do=load-sample]');
    await page.click('#import-form button[type=submit]');
    await page.waitForSelector('#import-result');
    const first = await page.locator('#import-result').innerText();
    assert.match(first, /New payments\s+7/);
    assert.match(first, /Duplicates skipped\s+1/);
    assert.match(first, /Lines that could not be read\s+2/);
    await page.click('#import-form button[type=submit]');
    const again = await page.locator('#import-result').innerText();
    assert.match(again, /New payments\s+0/);
    assert.match(again, /Duplicates skipped\s+8/);
    const before = await page.locator('h2:has-text("Waiting for a person")').innerText();
    await page.click('button[data-do=assign] >> nth=0');
    assert.notEqual(await page.locator('h2:has-text("Waiting for a person")').innerText(), before);
    assert.match(await page.locator('#check').innerText(), /Books balance/);
  });


  await check('prompt: a mock success posts once, and the same receipt in a statement is a duplicate', async () => {
    await go('#/prompt');
    assert.equal(await page.locator('input[name="prompt-provider"]:checked').getAttribute('value'), 'mock');
    assert.equal(await page.locator('#prompt-sandbox').isVisible(), false);
    const books = await page.locator('#check').innerText();
    await page.click('#prompt-send');
    await page.waitForSelector('#flash:has-text("Paid.")', { timeout: 15000 });
    assert.match(await flash(), /Paid\. KES 1,000\.00 from Atieno Wekesa is posted to the books \(receipt SMOKEPAID1\)/);
    assert.notEqual(await page.locator('#check').innerText(), books);
    assert.match(await page.locator('#check').innerText(), /Books balance/);
    const post = gateway.calls.find((c) => c.method === 'POST');
    assert.equal(post.host, MOCK_HOST);
    assert.equal(post.headers.authorization, 'Bearer pk_sandbox_duka_demo_4f9c2a7e');
    assert.ok(post.headers['idempotency-key']);
    assert.deepEqual(Object.keys(post.body).sort(), ['amount', 'description', 'phone', 'reference', 'scenario']);
    assert.equal(post.body.amount, 1000);
    assert.match(await page.locator('tr[data-request] td[data-label="Status"]').first().innerText(), /Posted to the books[\s\S]*SMOKEPAID1/);
    await go('#/mpesa');
    await page.fill('#csv-text', 'receipt,date,amount,phone\nSMOKEPAID1,2026-11-27 12:00:00,1000,0700 000 004\n');
    await page.click('#import-form button[type=submit]');
    const out = await page.locator('#import-result').innerText();
    assert.match(out, /New payments\s+0/);
    assert.match(out, /Duplicates skipped\s+1/);
  });

  await check('prompt: a late success is held for a person and the books do not change', async () => {
    await go('#/prompt');
    const books = await page.locator('#check').innerText();
    await page.selectOption('#prompt-scenario', 'late_success');
    await page.click('#prompt-send');
    await page.waitForSelector('#flash:has-text("holding this payment")', { timeout: 15000 });
    assert.equal(await page.locator('#check').innerText(), books);
    assert.match(await page.locator('#held-prompts').innerText(), /holding \(1\)/);
    assert.match(await page.locator('main').innerText(), /after the prompt had already timed out/);
    await page.fill('input[id^="why-"]', 'Member paid cash at the meeting');
    await page.click('button[data-do=dismiss-prompt]');
    assert.match(await flash(), /Set aside/);
    assert.equal(await page.locator('#held-prompts').count(), 0);
    assert.equal(await page.locator('#check').innerText(), books);
  });

  await check('prompt: a failed prompt changes nothing', async () => {
    await go('#/prompt');
    const books = await page.locator('#check').innerText();
    await page.selectOption('#prompt-scenario', 'wrong_pin');
    await page.click('#prompt-send');
    await page.waitForSelector('#flash:has-text("did not go through")', { timeout: 15000 });
    assert.equal(await page.locator('#check').innerText(), books);
  });

  await check('prompt: the sandbox needs an acknowledgement each time, and a success stays out of the books', async () => {
    await go('#/prompt');
    await page.check('input[name="prompt-provider"][value="sandbox"]');
    assert.equal(await page.locator('#prompt-sandbox').isVisible(), true);
    assert.match(await page.locator('#prompt-sandbox').innerText(), /real prompt to the number you enter[\s\S]*Use only your own number[\s\S]*has not been checked[\s\S]*KES 1 stands in for the contribution/);
    assert.equal(await page.locator('#prompt-phone').inputValue(), '');
    assert.equal(await page.locator('#prompt-ack').isChecked(), false);
    const sbxCalls = () => gateway.calls.filter((c) => c.host === SBX_HOST).length;
    const books = await page.locator('#check').innerText();
    await page.fill('#prompt-phone', '0712 345 678');
    await page.click('#prompt-send');
    assert.match(await page.locator('#prompt-ack-error').innerText(), /Tick the box/);
    assert.equal(sbxCalls(), 0);
    await page.check('#prompt-ack');
    await page.click('#prompt-send');
    await page.waitForSelector('#flash:has-text("Sandbox test recorded")', { timeout: 15000 });
    assert.equal(await page.locator('#check').innerText(), books);
    const post = gateway.calls.find((c) => c.host === SBX_HOST && c.method === 'POST');
    assert.equal(post.body.amount, 1);
    assert.equal(post.body.phone, '+254712345678');
    assert.equal('scenario' in post.body, false);
    assert.equal(await page.locator('#prompt-phone').inputValue(), '');
    assert.equal(await page.locator('#prompt-ack').isChecked(), false);
    assert.match(await page.locator('main').innerText(), /Sandbox test payments \(not in the books\)[\s\S]*SMOKESBX01/);
    // The provider choice is remembered; the acknowledgement and the number are not.
    await page.reload(); await page.waitForSelector('h1');
    assert.equal(await page.locator('input[name="prompt-provider"]:checked').getAttribute('value'), 'sandbox');
    assert.equal(await page.locator('#prompt-ack').isChecked(), false);
    assert.equal(await page.locator('#prompt-phone').inputValue(), '');
    assert.equal(await page.evaluate(() => JSON.stringify(localStorage)).then((t) => /0712|712345678|prompt-ack/.test(t)), false);
    await page.check('input[name="prompt-provider"][value="mock"]');
  });

  await check('prompt page fits a 320 px screen', async () => {
    await page.setViewportSize({ width: 320, height: 800 });
    await go('#/prompt');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'horizontal scroll at 320 px');
    await page.setViewportSize({ width: 1280, height: 900 });
  });

  await check('member statement renders', async () => {
    await go('#/members');
    await page.click('a:has-text("Atieno Wekesa")');
    await page.waitForSelector('h1:has-text("Statement: Atieno Wekesa")');
    assert.match(await page.locator('main').innerText(), /Savings history/);
  });

  await check('books: ledger check passes and an unbalanced entry is refused', async () => {
    await go('#/books');
    await page.click('button[data-do=verify]');
    assert.match(await page.locator('#check-result').innerText(), /Every entry balances/);
    await page.click('#probe-form button[type=submit]');
    assert.match(await page.locator('#probe-form .form-error').innerText(), /Entry does not balance: debits KES 1,000\.00 vs credits KES 900\.00/);
    await page.fill('#probe-credit', '1000');
    await page.click('#probe-form button[type=submit]');
    assert.match(await flash(), /It balanced/);
  });

  await check('state survives a reload and Reset restores the seed', async () => {
    await go('#/books');
    const entries = await page.locator('main .lede ~ * td.num').first().innerText();
    await page.reload(); await page.waitForSelector('h1');
    assert.equal(await page.locator('main .lede ~ * td.num').first().innerText(), entries);
    await page.click('#reset');
    assert.match(await flash(), /restored/);
    await go('#/loans');
    assert.equal(await page.locator('table:has(caption:text("All loans")) tbody tr').count(), 5);
  });

  assert.ok(gateway.calls.every((c) => [MOCK_HOST, SBX_HOST].includes(c.host)));
  assert.deepEqual(problems, [], `console problems: ${problems.join(' | ')}`);
  console.log('smoke test passed');
} catch (e) {
  console.error(`FAILED at: ${step}`);
  await page.screenshot({ path: process.env.SMOKE_SHOT ?? 'smoke-failure.png', fullPage: true }).catch(() => {});
  console.error(e);
  process.exitCode = 1;
} finally {
  await browser.close();
  server.close();
}
