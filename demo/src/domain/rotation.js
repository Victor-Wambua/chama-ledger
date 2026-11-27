// Port of App\Rotation\RotationService: one member receives the whole pot each month, in turn.
import { RotationError } from './errors.js';
import { CODE, balance, post, debit, credit } from './ledger.js';
import { addMonthsNoOverflow, startOfMonth, toDateString } from './dates.js';
import { seededShuffle } from './mt.js';

export const potSize = (state) => state.chama.mgrContributionCents * state.slots.length;
export const nextSlot = (state) => state.slots.filter((s) => s.status === 'scheduled').sort((a, b) => a.position - b.position)[0] ?? null;

/**
 * One payout per active member, one a month. With a seed the order is a repeatable
 * shuffle (a "draw"); without one it follows membership number.
 */
export function generate(state, firstMonth, seed = null) {
  if (state.slots.some((s) => s.status === 'paid')) {
    throw new RotationError('A payout has already been made, so the rotation can no longer be redrawn.');
  }
  state.swaps = [];
  state.slots = [];
  let members = state.members.filter((m) => m.active).sort((a, b) => a.no - b.no);
  if (members.length === 0) throw new RotationError('There are no active members to put in a rotation.');
  if (seed !== null) members = seededShuffle(members, seed);
  const start = startOfMonth(firstMonth);
  state.slots = members.map((m, i) => ({
    id: state.seq.slot++, memberId: m.id, position: i + 1, payoutMonth: addMonthsNoOverflow(start, i),
    status: 'scheduled', paidCents: null, paidOn: null, entryId: null,
  }));
  return state.slots;
}

/** Hand the pot to the member whose turn it is. Treasurer only; rounds are paid strictly in order. */
export function payout(state, slotId, treasurer, on) {
  const slot = state.slots.find((s) => s.id === slotId);
  if (treasurer.role !== 'treasurer') throw new RotationError('Only the treasurer can pay out the pot.');
  if (slot.status !== 'scheduled') throw new RotationError('This round has already been paid.');
  if (nextSlot(state)?.id !== slot.id) throw new RotationError('Rounds are paid in order. Pay the earlier round first.');
  const pot = potSize(state);
  if (pot === 0) throw new RotationError('The merry-go-round contribution is not set up for this chama.');
  if (balance(state, CODE.pot) < pot) throw new RotationError('The pot is not full yet. Not every member has paid their round contribution.');
  const member = state.members.find((m) => m.id === slot.memberId);
  const entry = post(state, on, `Merry-go-round payout to ${member.name}`, [
    debit(CODE.pot, pot), credit(CODE.cash, pot),
  ], { type: 'mgr_slot', id: slot.id });
  Object.assign(slot, { status: 'paid', paidCents: pot, paidOn: toDateString(on), entryId: entry.id });
  return slot;
}

/** A member asks to trade their turn with another member's. The chairperson decides. */
export function requestSwap(state, mineId, theirsId, requester, reason = null) {
  const mine = state.slots.find((s) => s.id === mineId);
  const theirs = state.slots.find((s) => s.id === theirsId);
  if (mine.memberId !== requester.id) throw new RotationError('You can only ask to swap your own turn.');
  if (mine.id === theirs.id) throw new RotationError('Choose another member’s turn in the same rotation.');
  if (mine.status !== 'scheduled' || theirs.status !== 'scheduled') throw new RotationError('A turn that has already been paid cannot be swapped.');
  const ids = [mine.id, theirs.id];
  if (state.swaps.some((s) => s.status === 'pending' && (ids.includes(s.slotId) || ids.includes(s.withSlotId)))) {
    throw new RotationError('One of these turns already has a swap request waiting.');
  }
  const swap = { id: state.seq.swap++, slotId: mine.id, withSlotId: theirs.id, requestedBy: requester.id, reason: reason || null, status: 'pending', decidedBy: null };
  state.swaps.push(swap);
  return swap;
}

/** Chairperson only. Approving trades the two members; the months stay where they are. */
export function decideSwap(state, swapId, chair, approve) {
  const swap = state.swaps.find((s) => s.id === swapId);
  if (chair.role !== 'chairperson') throw new RotationError('Only the chairperson can decide on a swap.');
  if (swap.status !== 'pending') throw new RotationError('This request has already been decided.');
  if (approve) {
    const a = state.slots.find((s) => s.id === swap.slotId);
    const b = state.slots.find((s) => s.id === swap.withSlotId);
    if (a.status !== 'scheduled' || b.status !== 'scheduled') throw new RotationError('One of these turns has been paid since the request was made.');
    [a.memberId, b.memberId] = [b.memberId, a.memberId];
  }
  Object.assign(swap, { status: approve ? 'approved' : 'rejected', decidedBy: chair.id });
  return swap;
}
