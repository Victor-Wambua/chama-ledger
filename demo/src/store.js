// Holds the book in memory, keeps a copy in localStorage (this browser only), and
// runs every action all-or-nothing, like the database transactions in the PHP app.
import { buildSeed } from './seed.js';
import { freezeEntries } from './domain/state.js';
import { isDomainError } from './domain/errors.js';
import { trialBalance } from './domain/ledger.js';
import { ensurePromptState } from './domain/prompts.js';

const KEY = 'chama-ledger-demo:v1';

export function localToday() {
  const q = new URLSearchParams(location.search).get('today');
  if (q && /^\d{4}-\d{2}-\d{2}$/.test(q)) return q;
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

export const store = {
  state: null,
  today: localToday(),
  actorId: 2,
  persisted: true,
  listeners: new Set(),

  async init() {
    try {
      const saved = JSON.parse(localStorage.getItem(KEY) ?? 'null');
      if (saved?.state?.v === 1 && Array.isArray(saved.state.entries)) {
        this.state = ensurePromptState(freezeEntries(saved.state));
        this.actorId = saved.actorId ?? 2;
        return;
      }
    } catch { this.persisted = false; }
    await this.reset();
  },

  async reset() {
    this.state = ensurePromptState(await buildSeed(this.today));
    this.actorId = 2;
    this.save();
    this.emit();
  },

  save() {
    try { localStorage.setItem(KEY, JSON.stringify({ state: this.state, actorId: this.actorId })); this.persisted = true; } catch { this.persisted = false; }
  },

  emit() { for (const fn of this.listeners) fn(); },

  member(id) { return this.state.members.find((m) => m.id === Number(id)); },
  get actor() { return this.member(this.actorId); },
  setActor(id) { this.actorId = Number(id); this.save(); this.emit(); },

  tb() { return trialBalance(this.state); },

  /**
   * Run an action on the book. If it throws, every change it made is undone.
   * Domain rule violations come back as { error }, anything else is a bug and is rethrown.
   */
  async run(fn) {
    const snapshot = structuredClone(this.state);
    try {
      const value = await fn(this.state);
      freezeEntries(this.state);
      this.save();
      this.emit();
      return { ok: true, value };
    } catch (e) {
      this.state = ensurePromptState(freezeEntries(snapshot));
      if (isDomainError(e)) return { ok: false, error: e.message };
      throw e;
    }
  },
};
