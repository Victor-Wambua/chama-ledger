import { store } from '../store.js';
import { CODE, balance, memberBalances } from '../domain/ledger.js';
import * as R from '../domain/rotation.js';
import { recordContribution } from '../domain/contributions.js';
import { seededShuffle } from '../domain/mt.js';
import { periodLong, dateLabel } from '../domain/dates.js';
import { esc, kes, num, field, errorSlot, memberOptions } from './dom.js';
import { submitAction, buttonAction } from './common.js';

/** Members who have not yet paid their share for the round that is next to be paid. */
function unpaidForNextRound(s) {
  const paidRounds = s.slots.filter((x) => x.status === 'paid').length;
  const owed = (paidRounds + 1) * s.chama.mgrContributionCents;
  const totals = memberBalances(s, CODE.pot);
  return s.members.filter((m) => m.active && (totals.get(m.id) ?? 0) < owed).map((m) => ({ member: m, short: owed - (totals.get(m.id) ?? 0) }));
}

export function view() {
  const s = store.state;
  const next = R.nextSlot(s);
  const pot = R.potSize(s);
  const inPot = balance(s, CODE.pot);
  const unpaid = unpaidForNextRound(s);
  const full = inPot >= pot;
  const nextMember = next && store.member(next.memberId);
  const pending = s.swaps.filter((x) => x.status === 'pending');
  const slotLabel = (slot) => `${esc(store.member(slot.memberId).name)} (${periodLong(slot.payoutMonth.slice(0, 7))})`;

  return {
    title: 'Merry-go-round',
    html: `
<h1>Merry-go-round</h1>
<p class="lede">Every member pays ${kes(s.chama.mgrContributionCents)} a month into one pot. Each month the whole pot goes to the next member in the drawn order. The pot has to be full first, rounds are paid in order, and only the treasurer pays out.</p>

${next ? `
<dl class="figures" aria-label="This round">
  <div><dt>Next to receive</dt><dd>${esc(nextMember.name)}<small>${periodLong(next.payoutMonth.slice(0, 7))}, round ${next.position} of ${s.slots.length}</small></dd></div>
  <div><dt>Pot needed</dt><dd>${kes(pot)}<small>${s.slots.length} × ${kes(s.chama.mgrContributionCents)}</small></dd></div>
  <div><dt>In the pot now</dt><dd>${kes(inPot)}<small>${full ? 'Full' : `${kes(pot - inPot)} short`}</small></dd></div>
</dl>

<h2>Run this round</h2>
<p class="notice">${unpaid.length ? `${unpaid.length} member${unpaid.length > 1 ? 's have' : ' has'} not paid for this round: ${unpaid.map((u) => esc(u.member.name)).join(', ')}.` : 'Every member has paid for this round.'}</p>
<div class="btnrow">
  <button data-do="collect" ${unpaid.length ? '' : 'disabled'}>Record the missing payments</button>
  <button data-do="payout" ${next ? '' : 'disabled'}>Pay out ${kes(pot)} to ${esc(nextMember.name)}</button>
</div>
<p class="muted notice">You are acting as ${esc(store.actor.name)} (${esc(store.actor.role)}). Try paying out while the pot is short, or as someone who is not the treasurer, to see the rules refuse. Recording the missing payments is a demo shortcut for the usual one-by-one entry on the contributions page.</p>
` : '<p>Every round has been paid. The cycle is complete.</p>'}

<h2>Order and payouts</h2>
<div class="tablewrap"><table class="stack">
  <caption class="sr">Rotation order</caption>
  <thead><tr><th scope="col" class="num">Round</th><th scope="col">Month</th><th scope="col">Member</th><th scope="col">Status</th><th scope="col" class="num">Paid (KES)</th></tr></thead>
  <tbody>${s.slots.map((x) => `<tr><td class="num" data-label="Round">${x.position}</td><td data-label="Month">${periodLong(x.payoutMonth.slice(0, 7))}</td><th scope="row" data-label="Member">${esc(store.member(x.memberId).name)}</th><td data-label="Status">${x.status === 'paid' ? `Paid ${dateLabel(x.paidOn)}` : next && x.id === next.id ? '<strong>Next</strong>' : 'Scheduled'}</td><td class="num" data-label="Paid">${x.status === 'paid' ? num(x.paidCents) : ''}</td></tr>`).join('')}</tbody>
</table></div>

<div class="cols even">
<div>
<h2>Swap turns</h2>
<p class="notice">A member can ask to trade turns with another member. Only the chairperson decides. The months stay where they are; the members trade places.</p>
${pending.length ? `<ul class="plain">${pending.map((x) => {
    const a = s.slots.find((q) => q.id === x.slotId); const b = s.slots.find((q) => q.id === x.withSlotId);
    return `<li>${slotLabel(a)} asks to swap with ${slotLabel(b)}.${x.reason ? ` Reason: ${esc(x.reason)}` : ''}
      <div class="btnrow"><button class="small" data-do="swap-decide" data-id="${x.id}" data-approve="1">Approve as ${esc(store.actor.name)}</button><button class="quiet small" data-do="swap-decide" data-id="${x.id}" data-approve="0">Reject</button></div></li>`;
  }).join('')}</ul>` : '<p>No swap requests are waiting.</p>'}
<form id="swap-form" data-form="swap" novalidate>
  ${field('swap-mine', 'Member asking', `<select id="swap-mine">${memberOptions({ ...s, members: s.members.filter((m) => s.slots.some((x) => x.memberId === m.id && x.status === 'scheduled')) }, 5)}</select>`)}
  ${field('swap-with', 'Wants to swap with', `<select id="swap-with">${memberOptions({ ...s, members: s.members.filter((m) => s.slots.some((x) => x.memberId === m.id && x.status === 'scheduled')) }, 9)}</select>`)}
  ${field('swap-reason', 'Reason (optional)', '<input id="swap-reason" type="text" maxlength="120" autocomplete="off">')}
  ${errorSlot}
  <button type="submit" class="quiet">Request swap</button>
</form>
</div>
<div>
<h2>Draw order</h2>
<p class="notice">A draw is a seeded shuffle, so the same seed always gives the same order and anyone can check it. This one reproduces PHP's <code>mt_srand</code> and <code>mt_rand</code>.</p>
<form id="draw-form" data-form="draw" novalidate>
  ${field('draw-seed', 'Seed (a whole number)', '<input id="draw-seed" type="number" min="1" max="2000000000" step="1" value="1" class="short">')}
  ${errorSlot}
  <div class="btnrow"><button type="submit" class="quiet" data-draw="preview">Preview the order</button><button type="submit" class="quiet" data-draw="redraw">Redraw the rotation</button></div>
</form>
<div id="draw-result" class="result" tabindex="-1" aria-live="polite"></div>
</div>
</div>
`,
  };
}

export const forms = {
  async swap(form) {
    const mineMember = Number(form.querySelector('#swap-mine').value);
    const withMember = Number(form.querySelector('#swap-with').value);
    const reason = form.querySelector('#swap-reason').value.trim().slice(0, 120);
    await submitAction(form, (s) => {
      const mine = s.slots.find((x) => x.memberId === mineMember && x.status === 'scheduled');
      const theirs = s.slots.find((x) => x.memberId === withMember && x.status === 'scheduled');
      return R.requestSwap(s, mine?.id, theirs?.id, s.members.find((m) => m.id === mineMember), reason);
    }, 'Swap requested. The chairperson decides.');
  },

  async draw(form, event) {
    const choice = event?.submitter?.dataset.draw ?? 'preview';
    const seed = Number(form.querySelector('#draw-seed').value);
    const out = document.getElementById('draw-result');
    if (!Number.isInteger(seed) || seed < 1 || seed > 2_000_000_000) {
      form.querySelector('#draw-seed-error').textContent = 'Enter a whole number from 1 to 2,000,000,000.';
      form.querySelector('#draw-seed').setAttribute('aria-invalid', 'true');
      return;
    }
    form.querySelector('#draw-seed-error').textContent = '';
    form.querySelector('#draw-seed').removeAttribute('aria-invalid');
    const s = store.state;
    if (choice === 'preview') {
      const order = seededShuffle(s.members.filter((m) => m.active).sort((a, b) => a.no - b.no), seed);
      out.innerHTML = `<h3>Seed ${seed} would give</h3><ol>${order.map((m) => `<li>${esc(m.name)}</li>`).join('')}</ol><p class="muted">A preview only. Nothing was changed.</p>`;
      return;
    }
    const first = s.slots[0]?.payoutMonth ?? store.today;
    const r = await submitAction(form, (st) => R.generate(st, first, seed), `Rotation redrawn with seed ${seed}.`);
    if (r.ok) return;
    out.innerHTML = '';
  },
};

export const clicks = {
  async collect() {
    const actor = store.actor;
    await buttonAction((s) => {
      const unpaid = unpaidForNextRound(s);
      for (const u of unpaid) recordContribution(s, u.member, u.short, store.today, { kind: 'merry_go_round', method: 'cash' });
      return unpaid.length;
    }, (n) => `Recorded the missing payments from ${n} member${n === 1 ? '' : 's'} as ${esc(actor.name)}. The pot should now be full.`);
  },
  async payout() {
    const actor = store.actor;
    await buttonAction((s) => R.payout(s, R.nextSlot(s)?.id, s.members.find((m) => m.id === actor.id), store.today), (slot) => `Paid ${kes(slot.paidCents)} to ${esc(store.member(slot.memberId).name)}. The pot is back to what is left.`);
  },
  async 'swap-decide'(el) {
    const id = Number(el.dataset.id);
    const approve = el.dataset.approve === '1';
    const actor = store.actor;
    await buttonAction((s) => R.decideSwap(s, id, s.members.find((m) => m.id === actor.id), approve), approve ? 'Swap approved. The two members traded places.' : 'Swap rejected. The order is unchanged.');
  },
};