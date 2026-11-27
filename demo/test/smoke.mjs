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
