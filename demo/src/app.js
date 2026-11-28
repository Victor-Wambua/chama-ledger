// Shell, router and event wiring. Views live in ui/*.js; the domain port lives in domain/*.js.
import { store } from './store.js';
import { format } from './domain/money.js';
import { esc } from './ui/dom.js';
import { flash } from './ui/common.js';
import * as overview from './ui/overview.js';
import * as pay from './ui/pay.js';
import * as prompt from './ui/prompt.js';
import * as loans from './ui/loans.js';
import * as rotation from './ui/rotation.js';
import * as mpesa from './ui/mpesa.js';
import * as members from './ui/members.js';
import * as books from './ui/books.js';
import * as about from './ui/about.js';

const ROUTES = [
  { key: '', label: 'Overview', mod: overview },
  { key: 'pay', label: 'Record a contribution', mod: pay },
  { key: 'prompt', label: 'Request by M-Pesa', mod: prompt },
  { key: 'loans', label: 'Loans', mod: loans },
  { key: 'rotation', label: 'Merry-go-round', mod: rotation },
  { key: 'mpesa', label: 'M-Pesa import', mod: mpesa },
  { key: 'members', label: 'Members', mod: members },
  { key: 'books', label: 'Books', mod: books },
  { key: 'about', label: 'How it works', mod: about },
];

const $ = (id) => document.getElementById(id);
const viewEl = $('view');
let current = { key: null, params: [] };

function parseHash() {
  const [key = '', ...params] = location.hash.replace(/^#\/?/, '').split('/');
  return { key, params };
}

function snapshotForm() {
  const values = {};
  viewEl.querySelectorAll('input[id], select[id], textarea[id]').forEach((el) => {
    if (el.type === 'file' || el.hasAttribute('data-fresh')) return;
    values[el.id] = el.type === 'checkbox' ? el.checked : el.value;
  });
  viewEl.querySelectorAll('input[type="radio"]:checked').forEach((el) => { values[`radio:${el.name}`] = el.value; });
  return { values, focus: document.activeElement?.id ?? null, scroll: window.scrollY };
}

function restoreForm(snap) {
  for (const [id, v] of Object.entries(snap.values)) {
    if (id.startsWith('radio:')) {
      const r = viewEl.querySelector(`input[type="radio"][name="${id.slice(6)}"][value="${v}"]`);
      if (r) r.checked = true;
      continue;
    }
    const el = document.getElementById(id);
    if (!el) continue;
    if (el.type === 'checkbox') el.checked = v; else el.value = v;
  }
  if (snap.focus && viewEl.contains(document.activeElement) === false) document.getElementById(snap.focus)?.focus({ preventScroll: true });
}

function render({ navigated = false } = {}) {
  const { key, params } = parseHash();
  const route = ROUTES.find((r) => r.key === key) ?? ROUTES[0];
  const sameView = !navigated && current.key === route.key && current.params.join('/') === params.join('/');
  const snap = sameView ? snapshotForm() : null;
  const { title, html } = route.mod.view(params);
  viewEl.innerHTML = html;
  route.mod.afterRender?.();
  current = { key: route.key, params };
  document.title = `${title} · Chama Ledger demo`;
  if (snap) { restoreForm(snap); route.mod.afterRender?.(); window.scrollTo(0, snap.scroll); }
  renderChrome(route.key);
  if (!sameView) {
    window.scrollTo(0, 0);
    const h1 = viewEl.querySelector('h1');
    if (h1) { h1.setAttribute('tabindex', '-1'); h1.focus({ preventScroll: true }); }
  }
}

let chromeBuilt = false;
function buildChrome() {
  $('nav').innerHTML = ROUTES.map((r) => `<li><a href="#/${r.key}" data-route="${r.key}">${esc(r.label)}</a></li>`).join('');
  const s = store.state;
  const opt = (m, text) => `<option value="${m.id}">${esc(text)}</option>`;
  $('actor').innerHTML = `<optgroup label="Officials">${s.members.filter((m) => m.role !== 'member').map((m) => opt(m, `${m.name}, ${m.role}`)).join('')}</optgroup><optgroup label="Members">${s.members.filter((m) => m.role === 'member').map((m) => opt(m, m.name)).join('')}</optgroup>`;
  chromeBuilt = true;
}

function renderChrome(activeKey) {
  if (!chromeBuilt) buildChrome();
  $('nav').querySelectorAll('a').forEach((a) => {
    if (a.dataset.route === activeKey) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
  });
  $('actor').value = String(store.actorId);
  const tb = store.tb();
  const check = $('check');
  check.className = `check${tb.isBalanced ? '' : ' bad'}`;
  check.innerHTML = tb.isBalanced
    ? `<b>Books balance</b>Debits ${format(tb.totalDebits)} equal credits ${format(tb.totalCredits)}.`
    : `<b>Books do not balance</b>Debits ${format(tb.totalDebits)}, credits ${format(tb.totalCredits)}.`;
}

// ---------------------------------------------------------------- events

const handlersFor = () => (ROUTES.find((r) => r.key === current.key) ?? ROUTES[0]).mod;

document.addEventListener('submit', async (event) => {
  const form = event.target.closest('form[data-form]');
  if (!form) return;
  event.preventDefault();
  const fn = handlersFor().forms?.[form.dataset.form];
  if (fn) await fn(form, event);
});

document.addEventListener('click', async (event) => {
  const el = event.target.closest('[data-do]');
  if (!el || el.disabled) return;
  const fn = handlersFor().clicks?.[el.dataset.do];
  if (fn) { event.preventDefault(); await fn(el, event); }
});

document.addEventListener('input', (event) => {
  const form = event.target.closest('form[data-form]');
  const fn = form && handlersFor().changes?.[form.dataset.form];
  if (fn && form.dataset.live !== undefined) fn(form, event);
  if (event.target.matches('[aria-invalid="true"]')) {
    event.target.removeAttribute('aria-invalid');
    const slot = document.getElementById(`${event.target.id}-error`);
    if (slot) slot.textContent = '';
  }
});

document.addEventListener('change', (event) => {
  const mod = handlersFor();
  const form = event.target.closest('form[data-form]');
  if (form && mod.changes?.[form.dataset.form]) mod.changes[form.dataset.form](form, event);
  else mod.changes?.['*']?.(null, event);
  if (event.target.id === 'actor') {
    store.setActor(event.target.value);
    flash(`You are now acting as ${esc(store.actor.name)} (${esc(store.actor.role)}).`, 'info');
  }
});

$('reset').addEventListener('click', async () => {
  await store.reset();
  mpesa.resetImport();
  prompt.resetPrompts();
  books.resetBooks();
  chromeBuilt = false;
  flash('Demo data restored to the starting books.', 'info');
  render({ navigated: false });
});

window.addEventListener('hashchange', () => {
  const el = $('flash');
  if (el && Date.now() - (flash.lastAt ?? 0) > 400) el.innerHTML = '';
  render({ navigated: true });
});

store.listeners.add(() => render());

store.init().then(() => {
  render({ navigated: true });
  prompt.resume();
  if ('serviceWorker' in navigator && location.protocol.startsWith('http')) {
    navigator.serviceWorker.register('sw.js').catch(() => {});
  }
});
