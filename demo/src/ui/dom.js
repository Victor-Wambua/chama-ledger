import { format, formatShort } from '../domain/money.js';
import { displayPhone } from '../domain/phone.js';

const ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
export const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ESC[c]);

export const kes = (cents) => format(cents);
export const num = (cents) => formatShort(cents);
export const phone = (p) => displayPhone(p);

/** <option> list. items: [{value, label}] */
export const options = (items, selected) => items
  .map((i) => `<option value="${esc(i.value)}"${String(i.value) === String(selected) ? ' selected' : ''}>${esc(i.label)}</option>`)
  .join('');

export const memberOptions = (state, selected, { activeOnly = true } = {}) => options(
  state.members.filter((m) => !activeOnly || m.active).map((m) => ({ value: m.id, label: `${m.no}. ${m.name}` })),
  selected,
);

export const titleCase = (s) => s.charAt(0).toUpperCase() + s.slice(1);

/** One field: label, control, optional help and an error slot linked with aria-describedby. */
export function field(id, label, control, help = '') {
  return `<div class="field"><label for="${id}">${esc(label)}</label>${control}${help ? `<p class="help" id="${id}-help">${help}</p>` : ''}<p class="field-error" id="${id}-error"></p></div>`;
}

/** Show or clear an error next to a field. */
export function setFieldError(form, id, message) {
  const input = form.querySelector(`#${id}`);
  const slot = form.querySelector(`#${id}-error`);
  if (!input || !slot) return;
  slot.textContent = message ?? '';
  if (message) {
    input.setAttribute('aria-invalid', 'true');
    input.setAttribute('aria-describedby', `${id}-error${form.querySelector(`#${id}-help`) ? ` ${id}-help` : ''}`);
  } else {
    input.removeAttribute('aria-invalid');
    input.setAttribute('aria-describedby', form.querySelector(`#${id}-help`) ? `${id}-help` : '');
    if (!form.querySelector(`#${id}-help`)) input.removeAttribute('aria-describedby');
  }
}

export function clearErrors(form) {
  form.querySelectorAll('.field-error').forEach((el) => { el.textContent = ''; });
  form.querySelectorAll('[aria-invalid]').forEach((el) => el.removeAttribute('aria-invalid'));
  const formMsg = form.querySelector('.form-error');
  if (formMsg) { formMsg.textContent = ''; formMsg.className = 'msg error form-error'; }
}

export function formError(form, message) {
  let el = form.querySelector('.form-error');
  if (!el) return;
  el.textContent = '';
  const b = document.createElement('b');
  b.textContent = 'Not allowed. ';
  el.append(b, document.createTextNode(message));
  el.className = 'msg error form-error';
}

export const errorSlot = '<p class="msg error form-error" role="alert"></p>';
