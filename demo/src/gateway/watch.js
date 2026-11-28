// Follow one gateway payment until it reaches a final state. Poll about every 1.5 s with back-off, pause while
// the page is hidden, honour Retry-After, and stop at a final state. A timeout is watched a little longer: a
// late success turns it into "needs a person", never into a posting.
import { LATE_WATCH_MS } from './config.js';

const FINAL = new Set(['succeeded', 'failed', 'cancelled', 'needs_review']);
export const isFinal = (status) => FINAL.has(status);

const sleepFor = (ms, signal) => new Promise((resolve) => {
  const t = setTimeout(resolve, ms);
  signal?.addEventListener('abort', () => { clearTimeout(t); resolve(); }, { once: true });
});

/**
 * @param fetchPayment  () => Promise<payment>   throws GatewayError
 * @param onPayment     (payment) => void|Promise  called with every answer
 * @param onTick        ({ elapsedMs, note }) => void  for the live status line
 * @returns 'final' | 'window' | 'aborted'
 */
export async function watchPayment({ fetchPayment, onPayment, onTick = () => {}, backoffMs, windowMs, signal, sleep = sleepFor, now = Date.now, isHidden = () => false, whenVisible = async () => {} }) {
  const startedAt = now();
  let attempt = 0;
  let timedOutAt = null;

  for (;;) {
    if (signal?.aborted) return 'aborted';
    const elapsedMs = now() - startedAt;
    if (elapsedMs > windowMs) return 'window';

    if (isHidden()) { onTick({ elapsedMs, note: 'paused' }); await whenVisible(); continue; }

    let waitMs = backoffMs[Math.min(attempt, backoffMs.length - 1)];
    try {
      const payment = await fetchPayment();
      await onPayment(payment);
      if (payment.status === 'timed_out') {
        timedOutAt ??= now();
        if (now() - timedOutAt >= LATE_WATCH_MS) return 'final';
      } else if (isFinal(payment.status)) return 'final';
      onTick({ elapsedMs: now() - startedAt, note: payment.status });
    } catch (e) {
      if (e?.kind === 'rate_limited') waitMs = Math.max(waitMs, (e.retryAfterSec ?? 30) * 1000);
      else if (e?.kind === 'not_found') return 'final';
      onTick({ elapsedMs: now() - startedAt, note: e?.kind ?? 'error' });
    }
    attempt++;
    await sleep(waitMs, signal);
  }
}
