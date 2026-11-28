import { store } from '../store.js';
import { importStatement, resolvePayment, ignorePayment, suggestMembers, MAX_ROWS } from '../domain/mpesa.js';
import { sampleStatement } from '../seed.js';
import { dateLabel } from '../domain/dates.js';
import { esc, num, phone } from './dom.js';
import { buttonAction, flash } from './common.js';
import { heldHtml, dismissClick } from './prompt.js';

let lastImport = null; // the latest import summary, shown until the next action elsewhere

const METHOD = { phone: 'phone number', account_ref: 'account reference', manual: 'by a person' };

function summary() {
  if (!lastImport) return '';
  const i = lastImport;
  return `<div class="result" id="import-result" tabindex="-1">
    <h3>Import result</h3>
    <dl class="kv">
      <dt>Lines read</dt><dd>${i.rowsTotal}</dd>
      <dt>New payments</dt><dd>${i.rowsNew}</dd>
      <dt>Matched to a member</dt><dd>${i.rowsMatched}</dd>
      <dt>Waiting for a person</dt><dd>${i.rowsNew - i.rowsMatched}</dd>
      <dt>Duplicates skipped</dt><dd>${i.rowsDuplicate}</dd>
      <dt>Lines that could not be read</dt><dd>${i.rowsInvalid}</dd>
    </dl>
    ${i.errors.length ? `<p><strong>Skipped lines</strong></p><ul class="plain">${i.errors.map((e) => `<li>${esc(e)}</li>`).join('')}</ul>` : ''}
    <p class="muted">Every new payment is already in the books: matched ones as savings, the rest as unidentified receipts.</p>
  </div>`;
}

export function view() {
  const s = store.state;
  const queue = s.mpesaTx.filter((t) => t.status === 'unmatched');
  const recent = [...s.mpesaTx].reverse().slice(0, 12);

  return {
    title: 'M-Pesa statement import',
    html: `
<h1>M-Pesa statement import</h1>
<p class="lede">Members are matched by phone number first, then by an account reference like <code>CHAMA-012</code>. A payment is only booked to a member when the evidence is unambiguous. The rest wait for a person. Re-importing a file never counts a payment twice.</p>

<div class="cols two">
<div>
<form id="import-form" data-form="import" novalidate>
  <div class="field"><label for="csv-text">Statement (CSV)</label>
    <textarea id="csv-text" spellcheck="false" aria-describedby="csv-help csv-error" placeholder="receipt,date,amount,phone,account_ref,payer_name"></textarea>
    <p class="help" id="csv-help">Paste a statement, load the invented sample, or choose a file. Files are read in your browser and go nowhere.</p>
    <p class="field-error" id="csv-error"></p></div>
  <div class="field"><label for="csv-file">Or choose a CSV file</label><input id="csv-file" type="file" accept=".csv,text/csv,text/plain" style="max-width:100%"></div>
  <p class="msg error form-error" role="alert"></p>
  <div class="btnrow"><button type="submit">Import statement</button><button type="button" class="quiet" data-do="load-sample">Load sample statement</button></div>
</form>
<details><summary>The CSV format</summary>
<p>Header names are not case-sensitive. <code>receipt</code>, <code>date</code> and <code>amount</code> are required; <code>phone</code>, <code>account_ref</code> and <code>payer_name</code> are optional.</p>
<pre>receipt,date,amount,phone,account_ref,payer_name
SAA1B2C3D4,2026-03-02 09:15:00,1000.00,0700 000 001,,Wanjiru Test</pre>
<p>Receipts are 6 to 20 letters or digits. Dates are <code>YYYY-MM-DD</code> or <code>DD/MM/YYYY</code>, with an optional time; impossible dates such as 31/02 are rejected, not rolled over. Amounts take at most two decimals. A line that cannot be read is reported with its number and skipped. At most ${MAX_ROWS.toLocaleString('en-US')} rows.</p>
</details>
</div>
<div>
${summary() || '<p class="muted">Load the sample, import it, then import it again to see duplicates skipped. The sample has a repeat of a payment already in the books, a phone and reference that disagree, an unknown payer and two broken lines.</p>'}
</div>
</div>

<h2>Waiting for a person (${queue.length})</h2>
${queue.length ? `<div class="tablewrap"><table class="stack">
  <caption class="sr">Unmatched M-Pesa payments</caption>
  <thead><tr><th scope="col">Receipt</th><th scope="col">Paid</th><th scope="col" class="num">KES</th><th scope="col">Payer</th><th scope="col">Why it is waiting</th><th scope="col">Assign to</th></tr></thead>
  <tbody>${queue.map((t) => {
    const sugg = suggestMembers(s, t.payerName);
    const options = [
      ...sugg.map((x) => `<option value="${x.member.id}">${esc(x.member.name)} (${x.score}% alike)</option>`),
      `<option value="">Choose a member</option>`,
      ...s.members.filter((m) => m.active && !sugg.some((x) => x.member.id === m.id)).map((m) => `<option value="${m.id}">${m.no}. ${esc(m.name)}</option>`),
    ].join('');
    return `<tr data-tx="${t.id}"><th scope="row" data-label="Receipt" class="mono">${esc(t.receipt)}</th><td data-label="Paid">${dateLabel(t.paidAt.slice(0, 10))}</td><td class="num" data-label="KES">${num(t.amountCents)}</td>
      <td data-label="Payer">${esc(t.payerName ?? 'No name')}<br><span class="muted">${t.phone ? esc(phone(t.phone)) : 'No phone'}${t.accountRef ? `, ref ${esc(t.accountRef)}` : ''}</span></td>
      <td data-label="Why">${esc(t.note ?? '')}</td>
      <td class="act"><label class="sr" for="assign-${t.id}">Assign receipt ${esc(t.receipt)} to</label><select id="assign-${t.id}" style="margin-bottom:6px">${options}</select>
        <div class="btnrow"><button class="small" data-do="assign" data-id="${t.id}">Assign</button><button class="quiet small" data-do="ignore" data-id="${t.id}">Set aside</button></div></td></tr>`;
  }).join('')}</tbody></table></div>
<p class="muted notice">Assigning moves the money from unidentified receipts to that member's savings. Setting aside leaves it visible as unidentified, for a refund or a payment that was not for the chama. A name is only ever a hint.</p>` : '<p>No payments are waiting.</p>'}

${heldHtml()}

<h2>Latest payments from statements</h2>
<div class="tablewrap"><table class="stack">
  <caption class="sr">Latest statement payments</caption>
  <thead><tr><th scope="col">Receipt</th><th scope="col">Paid</th><th scope="col" class="num">KES</th><th scope="col">Status</th><th scope="col">Member</th></tr></thead>
  <tbody>${recent.map((t) => `<tr><th scope="row" class="mono" data-label="Receipt">${esc(t.receipt)}</th><td data-label="Paid">${dateLabel(t.paidAt.slice(0, 10))}</td><td class="num" data-label="KES">${num(t.amountCents)}</td><td data-label="Status">${t.status === 'matched' ? `Matched by ${METHOD[t.matchMethod]}` : t.status === 'ignored' ? 'Set aside' : 'Waiting'}</td><td data-label="Member">${t.memberId ? esc(store.member(t.memberId).name) : ''}</td></tr>`).join('')}</tbody>
</table></div>
`,
  };
}

export const forms = {
  async import(form) {
    const text = form.querySelector('#csv-text').value;
    const err = form.querySelector('#csv-error');
    const input = form.querySelector('#csv-text');
    err.textContent = '';
    input.removeAttribute('aria-invalid');
    form.querySelector('.form-error').textContent = '';
    if (text.trim() === '') {
      err.textContent = 'Paste a statement or load the sample first.';
      input.setAttribute('aria-invalid', 'true');
      input.focus();
      return;
    }
    if (text.length > 1_000_000) { err.textContent = 'That is over 1 MB. Import a smaller file.'; input.setAttribute('aria-invalid', 'true'); return; }
    const r = await store.run((s) => importStatement(s, 'pasted-statement.csv', text));
    if (!r.ok) {
      err.textContent = r.error;
      input.setAttribute('aria-invalid', 'true');
      input.focus();
      return;
    }
    lastImport = r.value;
    flash(`Imported ${r.value.rowsNew} new payment${r.value.rowsNew === 1 ? '' : 's'}; ${r.value.rowsDuplicate} duplicate${r.value.rowsDuplicate === 1 ? '' : 's'} skipped. The books still balance.`);
    store.emit();
    document.getElementById('import-result')?.focus();
  },
};

export const clicks = {
  'load-sample'() {
    document.getElementById('csv-text').value = sampleStatement(store.today);
    document.getElementById('csv-error').textContent = '';
    flash('Sample statement loaded. Nothing is imported until you press Import statement.', 'info');
  },
  async assign(el) {
    const id = Number(el.dataset.id);
    const sel = document.getElementById(`assign-${id}`);
    if (!sel.value) { flash('Choose a member to assign this payment to.', 'error'); sel.focus(); return; }
    const memberId = Number(sel.value);
    await buttonAction((s) => resolvePayment(s, id, s.members.find((m) => m.id === memberId)), `Assigned to ${esc(store.member(memberId).name)}. The cash did not move; the credit moved from unidentified receipts to their savings.`);
  },
  'dismiss-prompt': dismissClick,
  async ignore(el) {
    const id = Number(el.dataset.id);
    await buttonAction((s) => ignorePayment(s, id, 'Set aside in the demo'), 'Payment set aside. The money stays visible as unidentified.');
  },
};

export const resetImport = () => { lastImport = null; };
export const changes = {
  import(form, event) {
    if (event.target.id !== 'csv-file') return;
    const file = event.target.files?.[0];
    if (!file) return;
    const err = form.querySelector('#csv-error');
    if (file.size > 1_000_000) { err.textContent = 'That file is over 1 MB. Import a smaller file.'; return; }
    const reader = new FileReader();
    reader.onload = () => { form.querySelector('#csv-text').value = String(reader.result); err.textContent = ''; flash(`Loaded ${esc(file.name)}. Nothing is imported until you press Import statement.`, 'info'); };
    reader.onerror = () => { err.textContent = 'Could not read that file.'; };
    reader.readAsText(file);
  },
};
