// Writes scenarios.json: the inputs both the PHP parity test and the JS parity test run.
// The expected results are NOT written here. They come from the real PHP services
// (tests/Feature/DemoParityTest.php writes vectors.json) and the JS port must match them.
import { writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));

const NAMES = ['Wanjiru Test', 'Achieng Demo', 'Baraka Sample', 'Kamau Example', 'Zawadi Mock', 'Imani Fixture', 'Neema Sketch', 'Tumaini Draft'];
const roles = { 1: 'chairperson', 2: 'treasurer', 3: 'secretary' };
const members = (n, extra = {}) => Array.from({ length: n }, (_, i) => ({
  no: i + 1, name: NAMES[i], phone: `+2547000000${String(i + 1).padStart(2, '0')}`, role: roles[i + 1] ?? 'member', joined_on: '2026-01-01', active: true, ...extra,
}));

const STATEMENT = `receipt,date,amount,phone,account_ref,payer_name
SAA1B2C3D4,2026-03-02 09:15:00,1000.00,0700 000 001,,Wanjiru Test
SAA1B2C3D5,2026-03-03 18:40:12,1000,254700000002,CHAMA-002,Achieng Demo
SAA1B2C3D6,2026-03-04 07:05:00,1000,0799999999,CHAMA-003,Someone Else
SAA1B2C3D7,2026-03-05 12:00:00,500,0711111111,sav,Wanjiru Tst
SAA1B2C3D8,2026-03-06,2500.50,,CHAMA 004,
`;

const scenarios = [];

scenarios.push({
  name: 'contributions: arrears first, one entry per payment',
  now: '2026-06-30',
  chama: { cycle_started_on: '2026-01-01', contribution_cents: 100000, mgr_contribution_cents: 50000 },
  members: [...members(6), { no: 7, name: 'Late Joiner', phone: '+254700000077', role: 'member', joined_on: '2026-03-15', active: true }, { no: 8, name: 'Left Group', phone: '+254700000078', role: 'member', joined_on: '2026-01-01', active: false }],
  steps: [
    { op: 'contribute', member: 4, amount: '500', date: '2026-01-08' },
    { op: 'contribute', member: 4, amount: '2300', date: '2026-03-05' },
    { op: 'contribute', member: 5, amount: '1800', date: '2026-01-08' },
    { op: 'contribute', member: 5, amount: '1000', date: '2026-03-01', period: '2026-01' },
    { op: 'contribute', member: 5, amount: '500', date: '2026-03-01', kind: 'merry_go_round' },
    { op: 'contribute', member: 6, amount: '1,000.50', date: '2026-02-10', method: 'mpesa', reference: 'SXX0000001' },
    { op: 'contribute', member: 6, amount: '0', date: '2026-02-10' },
    { op: 'contribute', member: 7, amount: '5000', date: '2026-05-20' },
    { op: 'contribute', member: 4, amount: '2000', date: '2026-04-05' },
    { op: 'voidContribution', ref: 8, reason: 'Entered against the wrong member' },
    { op: 'voidContribution', ref: 8, reason: 'again' },
    { op: 'contribute', member: 1, amount: '10000', date: '2025-12-15' },
    { op: 'contribute', member: 2, amount: '1234.56', date: '2026-06-01' },
  ],
});

scenarios.push({
  name: 'loans: flat lifecycle with penalties and early settlement',
  now: '2026-09-01',
  chama: { loan_interest_bps: 500, loan_method: 'flat', loan_penalty_bps: 500, loan_default_after_days: 90 },
  members: members(6),
  steps: [
    ...[1, 2, 3, 4, 5, 6].map((m) => ({ op: 'contribute', member: m, amount: '9000', date: '2026-01-10' })),
    { op: 'available', member: 4 },
    { op: 'loanApply', id: 'A', member: 4, amount: '20000', term: 6, purpose: 'Stock', date: '2026-01-12' },
    { op: 'loanApply', id: 'X', member: 4, amount: '30000', term: 6, date: '2026-01-12' },
    { op: 'loanApply', id: 'X', member: 4, amount: '1000', term: 13, date: '2026-01-12' },
    { op: 'loanDecide', loan: 'A', official: 4, approve: true },
    { op: 'loanDecide', loan: 'A', official: 5, approve: true },
    { op: 'loanDecide', loan: 'A', official: 1, approve: true },
    { op: 'loanDecide', loan: 'A', official: 1, approve: true },
    { op: 'loanDecide', loan: 'A', official: 2, approve: true },
    { op: 'loanDisburse', loan: 'A', treasurer: 1, date: '2026-01-15' },
    { op: 'loanDisburse', loan: 'A', treasurer: 2, date: '2026-01-15' },
    { op: 'loanDisburse', loan: 'A', treasurer: 2, date: '2026-01-15' },
    { op: 'available', member: 4 },
    { op: 'loanRepay', loan: 'A', amount: '5000', date: '2026-02-15' },
    { op: 'loanRepay', loan: 'A', amount: '100000', date: '2026-02-16' },
    { op: 'loanChecks', date: '2026-04-01' },
    { op: 'loanChecks', date: '2026-04-02' },
    { op: 'loanRepay', loan: 'A', amount: '4000', date: '2026-04-03' },
    { op: 'loanQuote', loan: 'A', date: '2026-05-01' },
    { op: 'loanSettle', loan: 'A', date: '2026-05-01' },
    { op: 'loanSettle', loan: 'A', date: '2026-05-02' },
    { op: 'loanApply', id: 'B', member: 5, amount: '12000', term: 3, date: '2026-05-02' },
    { op: 'loanDecide', loan: 'B', official: 1, approve: false },
    { op: 'loanDecide', loan: 'B', official: 2, approve: true },
    { op: 'loanApply', id: 'C', member: 6, amount: '8000', term: 2, date: '2026-05-03' },
    { op: 'loanDecide', loan: 'C', official: 1, approve: true },
    { op: 'loanDecide', loan: 'C', official: 3, approve: true },
    { op: 'loanDisburse', loan: 'C', treasurer: 2, date: '2026-05-04' },
    { op: 'loanRepay', loan: 'C', amount: '4160', date: '2026-06-04' },
  ],
});

scenarios.push({
  name: 'loans: reducing balance, default flag and recovery',
  now: '2026-12-01',
  chama: { loan_interest_bps: 200, loan_method: 'reducing', loan_penalty_bps: 250, loan_default_after_days: 60, approvals_required: 1, loan_limit_multiple: 4 },
  members: members(5),
  steps: [
    ...[1, 2, 3, 4, 5].map((m) => ({ op: 'contribute', member: m, amount: '6000', date: '2026-01-10' })),
    { op: 'loanApply', id: 'R', member: 4, amount: '12000', term: 12, date: '2026-01-31' },
    { op: 'loanDecide', loan: 'R', official: 1, approve: true },
    { op: 'loanDisburse', loan: 'R', treasurer: 2, date: '2026-01-31' },
    { op: 'loanRepay', loan: 'R', amount: '1134.72', date: '2026-02-28' },
    { op: 'loanChecks', date: '2026-05-10' },
    { op: 'loanChecks', date: '2026-07-01' },
    { op: 'loanApply', id: 'Z', member: 4, amount: '100', term: 2, date: '2026-07-02' },
    { op: 'loanRepay', loan: 'R', amount: '3000', date: '2026-07-02' },
    { op: 'loanChecks', date: '2026-07-03' },
    { op: 'loanRepay', loan: 'R', amount: '2000', date: '2026-07-03' },
    { op: 'loanQuote', loan: 'R', date: '2026-08-15' },
    { op: 'loanSettle', loan: 'R', date: '2026-08-15' },
    { op: 'loanApply', id: 'Q', member: 5, amount: '24000', term: 1, date: '2026-08-16' },
    { op: 'loanApply', id: 'Q', member: 5, amount: '23000', term: 1, date: '2026-08-16' },
    { op: 'loanDecide', loan: 'Q', official: 1, approve: true },
    { op: 'loanDisburse', loan: 'Q', treasurer: 2, date: '2026-08-17' },
    { op: 'loanRepay', loan: 'Q', amount: '23460', date: '2026-09-17' },
  ],
});

scenarios.push({
  name: 'merry-go-round: draw, pot rules, payouts and swaps',
  now: '2026-06-30',
  chama: { mgr_contribution_cents: 50000, cycle_started_on: '2026-01-01' },
  members: [...members(7), { no: 8, name: 'Left Group', phone: '+254700000078', role: 'member', joined_on: '2026-01-01', active: false }],
  steps: [
    { op: 'rotationGenerate', firstMonth: '2026-01-17', seed: null },
    { op: 'rotationGenerate', firstMonth: '2026-01-17', seed: 42 },
    { op: 'rotationGenerate', firstMonth: '2026-01-17', seed: 42 },
    { op: 'rotationGenerate', firstMonth: '2026-01-17', seed: 7 },
    { op: 'rotationGenerate', firstMonth: '2026-02-01', seed: 20260101 },
    { op: 'rotationGenerate', firstMonth: '2026-01-01', seed: 1 },
    { op: 'payout', treasurer: 2, date: '2026-01-31' },
    ...[1, 2, 3, 4, 5, 6, 7].map((m) => ({ op: 'contribute', member: m, amount: '1000', date: '2026-01-05', kind: 'merry_go_round' })),
    { op: 'payout', treasurer: 1, date: '2026-01-31' },
    { op: 'swapRequest', a: 1, b: 2, requester: 1, reason: 'School fees in March' },
    { op: 'swapRequest', a: 1, b: 3, requester: 3 },
    { op: 'swapRequest', a: 2, b: 1, requester: 2 },
    { op: 'swapDecide', index: 0, chair: 2, approve: true },
    { op: 'swapDecide', index: 0, chair: 1, approve: true },
    { op: 'swapDecide', index: 0, chair: 1, approve: true },
    { op: 'swapRequest', a: 4, b: 5, requester: 4 },
    { op: 'swapDecide', index: 1, chair: 1, approve: false },
    { op: 'payout', treasurer: 2, date: '2026-01-31' },
    { op: 'payout', treasurer: 2, date: '2026-02-28' },
    { op: 'rotationGenerate', firstMonth: '2026-01-01', seed: 9 },
  ],
});

scenarios.push({
  name: 'mpesa: matching, queue, idempotent re-import',
  now: '2026-03-31',
  chama: { cycle_started_on: '2026-03-01', contribution_cents: 100000 },
  members: [
    { no: 1, name: 'Wanjiru Test', phone: '+254700000001', role: 'chairperson', joined_on: '2026-03-01', active: true },
    { no: 2, name: 'Achieng Demo', phone: '+254700000002', role: 'treasurer', joined_on: '2026-03-01', active: true },
    { no: 3, name: 'Baraka Sample', phone: '+254700000003', role: 'member', joined_on: '2026-03-01', active: true },
    { no: 4, name: 'Kamau Example', phone: '+254700000004', role: 'member', joined_on: '2026-03-01', active: true },
    { no: 9, name: 'Twin Phone', phone: '+254700000009', role: 'member', joined_on: '2026-03-01', active: false },
  ],
  steps: [
    { op: 'import', csv: STATEMENT },
    { op: 'import', csv: STATEMENT },
    { op: 'suggest', name: 'Wanjiru Tst' },
    { op: 'suggest', name: 'Tst Wanjiru' },
    { op: 'suggest', name: 'achieng' },
    { op: 'suggest', name: '' },
    { op: 'resolve', receipt: 'SAA1B2C3D7', member: 1 },
    { op: 'resolve', receipt: 'SAA1B2C3D7', member: 1 },
    { op: 'import', csv: 'receipt,date,amount,phone\nOVR0000001,2026-03-01,100,0700000001\nOVR0000002,2026-03-02,100,0700000001\n' },
    { op: 'import', csv: 'receipt,date,amount,phone\nOVR0000002,2026-03-02,100,0700000001\nOVR0000003,2026-03-03,100,0700000001\nOVR0000003,2026-03-03,100,0700000001\n' },
    { op: 'import', csv: '﻿Receipt,DATE,Amount,Phone,Account_Ref,Payer_Name\n\nabc123xyz9,06/03/2026 14:30,"1,250.50",+254 700 000 001,CHAMA-001,\n' },
    { op: 'import', csv: 'receipt,date,amount,phone,account_ref\nGOOD123456,2026-03-01,100,0700000001,\nbad,2026-03-01,100,,\nGOOD123457,31/02/2026,100,,\nGOOD123458,2026-03-01,-5,,\nGOOD123459,2026-03-01,1.234,,\nGOOD123460,2026-03-01,KES 1,500,,CHAMA-2\n' },
    { op: 'import', csv: 'date,amount\n2026-01-01,100\n' },
    { op: 'import', csv: '' },
    { op: 'import', csv: 'receipt,date,amount,phone,account_ref,payer_name\nQUOTE00001,2026-03-09 08:00,750,,"CHAMA-003","Baraka, ""BJ"" Sample"\nQUOTE00002,2026-03-09 08:01,300,0722222222,"CHAMA\n-004",\n' },
    { op: 'import', csv: 'receipt,date,amount,phone,account_ref\nPHONEREF01,2026-03-10,500,0700000002,CHAMA-003\nPHONEREF02,2026-03-10,500,0700000009,\nPHONEREF03,2026-03-10,500,,CHAMA-099\n' },
    { op: 'ignore', receipt: 'PHONEREF01', reason: 'Wrong paybill, refund to payer' },
    { op: 'ignore', receipt: 'PHONEREF02', reason: 'Not a chama payment' },
    { op: 'resolve', receipt: 'PHONEREF02', member: 9 },
    { op: 'resolve', receipt: 'PHONEREF03', member: 4 },
    ...[
      ['0700000001', null], ['0700000001', 'CHAMA-001'], ['0700000002', 'CHAMA-003'], [null, 'chama-1'], [null, 'Chama 001'],
      [null, 'CHAMA_001'], [null, 'CHAMA001'], [null, 'CHAMA-099'], [null, 'SAVINGS'], [null, 'CHAMA-001 rent'], [null, ''],
      ['0700 000 003', null], ['700000004', 'chama#4'], ['12345', null], [null, null], ['0700000009', null], [null, 'CHAMA:0009'],
    ].map(([phone, ref]) => ({ op: 'match', phone, ref })),
  ],
});

// Gateway-confirmed posting: a prompt is only booked when the gateway says succeeded, and only once,
// whichever order the pasted statement line and the gateway's answer arrive in.
const promptMembers = [
  ...members(6),
  { no: 7, name: 'No Phone', phone: null, role: 'member', joined_on: '2026-01-01', active: true },
  { no: 8, name: 'Left Group', phone: '+254700000078', role: 'member', joined_on: '2026-01-01', active: false },
];
const lineFor = (receipt, amount, phone) => `receipt,date,amount,phone\n${receipt},2026-03-10 12:00:10,${amount},${phone}\n`;
const succeeded = (id, receipt, extra = {}) => ({ id, status: 'succeeded', receipt, ...extra });

scenarios.push({
  name: 'prompts: gateway-confirmed posting is idempotent',
  now: '2026-03-31',
  chama: { cycle_started_on: '2026-01-01', contribution_cents: 100000, mgr_contribution_cents: 50000 },
  members: promptMembers,
  steps: [
    { op: 'promptOpen', id: 'a', member: 4, amount: '2500' },
    { op: 'promptPay', request: 'a', payment: { id: 'pay_idem_a', status: 'pending' } },
    { op: 'promptPay', request: 'a', payment: succeeded('pay_idem_a', 'PRM0000001', { amountKes: 2500 }) },
    { op: 'promptPay', request: 'a', payment: succeeded('pay_idem_a', 'PRM0000001') },
    { op: 'import', csv: `receipt,date,amount,phone\nPRM0000001,2026-03-10 12:00:20,2500,0700000004\nPRM0000099,2026-03-11 08:00:00,1000,0700000005\n` },
    { op: 'promptOpen', id: 'b', member: 5, amount: '1,000', period: '2026-02' },
    { op: 'promptPay', request: 'b', payment: succeeded('pay_idem_b', 'prm0000002') },
    { op: 'promptPay', request: 'b', payment: succeeded('pay_idem_b', 'PRM0000002') },
    { op: 'promptOpen', id: 'c', member: 2, amount: '1000' },
    { op: 'import', csv: lineFor('PRM0000003', 1000, '0700000002') },
    { op: 'promptPay', request: 'c', payment: succeeded('pay_idem_c', 'PRM0000003') },
    { op: 'promptPay', request: 'c', payment: succeeded('pay_idem_c', 'PRM0000003') },
    { op: 'promptOpen', id: 'd', member: 3, amount: '1000' },
    { op: 'import', csv: lineFor('PRM0000004', 1000, '0799999999') },
    { op: 'promptPay', request: 'd', payment: succeeded('pay_idem_d', 'PRM0000004') },
    { op: 'promptPay', request: 'd', payment: succeeded('pay_idem_d', 'PRM0000004') },
    { op: 'promptOpen', id: 'e', member: 1, amount: '1000' },
    { op: 'import', csv: lineFor('PRM0000005', 1000, '0700000006') },
    { op: 'promptPay', request: 'e', payment: succeeded('pay_idem_e', 'PRM0000005') },
    { op: 'promptPay', request: 'e', payment: succeeded('pay_idem_e', 'PRM0000005') },
    { op: 'promptOpen', id: 'f', member: 6, amount: '1000' },
    { op: 'promptPay', request: 'f', payment: succeeded('pay_idem_a', 'PRM0000006') },
    { op: 'promptPay', request: 'f', payment: succeeded('pay_idem_f', 'PRM0000006', { updatedAt: '2026-03-10T22:30:00.000Z' }) },
    { op: 'import', csv: lineFor('PRM0000006', 1000, '0700000006') },
    { op: 'promptOpen', id: 'g', member: 1, amount: '10.50' },
    { op: 'promptOpen', id: 'g', member: 1, amount: '0' },
    { op: 'promptOpen', id: 'g', member: 1, amount: '150001' },
    { op: 'promptOpen', id: 'g', member: 1, amount: '1000', period: '2026-13' },
    { op: 'promptOpen', id: 'g', member: 7, amount: '1000' },
    { op: 'promptOpen', id: 'g', member: 8, amount: '1000' },
    { op: 'promptOpen', id: 'h', member: 1, amount: '150000' },
  ],
});

// Everything that is not a plain success leaves the books alone.
scenarios.push({
  name: 'prompts: held, failed and timed-out payments never post',
  now: '2026-03-31',
  chama: { cycle_started_on: '2026-01-01', contribution_cents: 100000 },
  members: promptMembers,
  steps: [
    { op: 'promptOpen', id: 'a', member: 1, amount: '1000' },
    { op: 'promptPay', request: 'a', payment: { id: 'pay_held_a', status: 'needs_review', receipt: 'HLD0000001', flags: ['late_success'] } },
    { op: 'promptPay', request: 'a', payment: succeeded('pay_held_a', 'HLD0000001') },
    { op: 'promptDismiss', request: 'a', reason: 'Member paid cash at the meeting' },
    { op: 'promptDismiss', request: 'a', reason: 'again' },
    { op: 'promptOpen', id: 'b', member: 2, amount: '1000' },
    { op: 'promptPay', request: 'b', payment: { id: 'pay_held_b', status: 'needs_review', receipt: 'HLD0000002', flags: ['settled_by_query', 'callback_query_mismatch'] } },
    { op: 'promptOpen', id: 'c', member: 3, amount: '1000' },
    { op: 'promptPay', request: 'c', payment: { id: 'pay_held_c', status: 'needs_review' } },
    { op: 'promptDismiss', request: 'c', reason: 'No such payment on the statement' },
    { op: 'promptOpen', id: 'd', member: 4, amount: '1000' },
    { op: 'promptPay', request: 'd', payment: { id: 'pay_held_d', status: 'failed' } },
    { op: 'promptPay', request: 'd', payment: succeeded('pay_held_d', 'HLD0000004') },
    { op: 'promptDismiss', request: 'd', reason: 'not held' },
    { op: 'promptOpen', id: 'e', member: 5, amount: '1000' },
    { op: 'promptPay', request: 'e', payment: { id: 'pay_held_e', status: 'timed_out' } },
    { op: 'promptPay', request: 'e', payment: { id: 'pay_held_e', status: 'timed_out' } },
    { op: 'promptPay', request: 'e', payment: { id: 'pay_held_e', status: 'needs_review', receipt: 'HLD0000005', flags: ['late_success'] } },
    { op: 'promptOpen', id: 'f', member: 6, amount: '1000' },
    { op: 'promptPay', request: 'f', payment: { id: 'pay_held_f', status: 'cancelled' } },
    { op: 'promptOpen', id: 'g', member: 1, amount: '1000' },
    { op: 'promptPay', request: 'g', payment: succeeded('pay_held_g', 'HLD0000007', { amountKes: 999 }) },
    { op: 'promptOpen', id: 'h', member: 2, amount: '1000' },
    { op: 'promptPay', request: 'h', payment: succeeded('pay_held_h', 'HLD0000008', { reference: 'CONTRIB-999999' }) },
    { op: 'promptOpen', id: 'i', member: 3, amount: '1000' },
    { op: 'promptPay', request: 'i', payment: { id: 'pay_held_i', status: 'succeeded' } },
    { op: 'promptOpen', id: 'j', member: 4, amount: '1000' },
    { op: 'promptPay', request: 'j', payment: succeeded('pay_held_j', 'ab') },
    { op: 'promptOpen', id: 'k', member: 5, amount: '1000' },
    { op: 'promptPay', request: 'k', payment: succeeded('pay_held_k', 'HLD0000011', { flags: ['unverified_success'] }) },
    { op: 'promptOpen', id: 'l', member: 6, amount: '1000' },
    { op: 'promptPay', request: 'l', payment: { id: 'pay_held_l', status: 'pending', flags: ['no_result_before_deadline'] } },
    { op: 'promptPay', request: 'l', payment: { id: 'pay_held_l', status: 'strange_new_state' } },
  ],
});

// A larger randomised run: the same seeded generator on both sides is not needed because
// the steps themselves are written out here, so PHP and JS run exactly the same inputs.
{
  let s = 20260101;
  const rnd = (n) => { s = (Math.imul(s, 1664525) + 1013904223) >>> 0; return s % n; };
  const steps = [];
  for (let i = 0; i < 160; i++) {
    const month = 1 + rnd(9);
    const day = 1 + rnd(28);
    const date = `2026-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
    const kind = rnd(5) === 0 ? 'merry_go_round' : 'savings';
    const cents = (100 + rnd(400000));
    steps.push({ op: 'contribute', member: 1 + rnd(8), amount: (cents / 100).toFixed(2), date, kind, ...(rnd(6) === 0 ? { period: `2026-${String(1 + rnd(9)).padStart(2, '0')}` } : {}) });
    if (rnd(12) === 0) steps.push({ op: 'voidContribution', ref: steps.length - 1 - 0, reason: 'Entered in error' });
  }
  scenarios.push({
    name: 'ledger: 160 random contributions and voids',
    now: '2026-12-01',
    chama: { cycle_started_on: '2026-01-01', contribution_cents: 150000, mgr_contribution_cents: 50000 },
    members: members(8),
    steps,
  });
}

writeFileSync(join(here, 'scenarios.json'), `${JSON.stringify(scenarios, null, 1)}\n`);
console.log(`wrote ${scenarios.length} scenarios, ${scenarios.reduce((n, s) => n + s.steps.length, 0)} steps`);
