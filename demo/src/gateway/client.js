// The one place this page talks to the payments gateway. It uses only fetch, so tests hand it a stub.
// Documented endpoints only: POST /v1/payments, GET /v1/payments/:id, GET /v1/payments?reference=.

export class GatewayError extends Error {
  constructor(kind, message, extra = {}) {
    super(message);
    this.name = 'GatewayError';
    this.kind = kind;
    this.status = extra.status ?? null;
    this.code = extra.code ?? null;
    this.field = extra.field ?? null;
    this.retryAfterSec = extra.retryAfterSec ?? null;
  }
  /** True when the gateway certainly created no payment, so nothing can arrive later. */
  get nothingWasCreated() { return ['rate_limited', 'over_cap', 'validation', 'unauthorized'].includes(this.kind); }
}

/** Retry-After is seconds or an HTTP date; clamp to something a person will wait for. */
export function parseRetryAfter(header, nowMs = Date.now()) {
  if (!header) return null;
  const t = String(header).trim();
  let sec;
  if (/^\d+$/.test(t)) sec = Number(t);
  else {
    const at = Date.parse(t);
    if (Number.isNaN(at)) return null;
    sec = Math.ceil((at - nowMs) / 1000);
  }
  return Math.min(600, Math.max(1, sec));
}

/** The gateway's snake_case payment, as the domain code wants it. */
export function toPayment(raw) {
  return {
    id: String(raw.id ?? ''), reference: String(raw.reference ?? ''), amountKes: Number(raw.amount ?? 0), status: String(raw.status ?? ''),
    receipt: typeof raw.mpesa_receipt === 'string' ? raw.mpesa_receipt : null,
    phoneMasked: typeof raw.phone_masked === 'string' ? raw.phone_masked : null,
    resultCode: raw.result_code ?? null, resultDesc: typeof raw.result_desc === 'string' ? raw.result_desc : null,
    flags: Array.isArray(raw.flags) ? raw.flags.filter((f) => typeof f === 'string') : [],
    updatedAt: typeof raw.updated_at === 'string' ? raw.updated_at : null, expiresAt: typeof raw.expires_at === 'string' ? raw.expires_at : null,
  };
}

export function createGatewayClient({ url, key, fetch: fetchImpl, timeoutMs = 10_000 }) {
  const base = url.replace(/\/+$/, '');
  const doFetch = (u, init) => (fetchImpl ?? globalThis.fetch.bind(globalThis))(u, init);

  async function call(path, { method = 'GET', body, headers = {} } = {}) {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), timeoutMs);
    let res;
    try {
      res = await doFetch(`${base}${path}`, {
        method, signal: ctrl.signal, cache: 'no-store',
        headers: { Accept: 'application/json', Authorization: `Bearer ${key}`, ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}), ...headers },
        ...(body !== undefined ? { body: JSON.stringify(body) } : {}),
      });
    } catch {
      throw new GatewayError('unreachable', 'Could not reach the payment gateway.');
    } finally {
      clearTimeout(timer);
    }
    let json = null;
    try { json = await res.json(); } catch { /* not JSON */ }
    const data = json && typeof json === 'object' ? json : {};
    if (res.ok && data.data !== undefined) return { status: res.status, data: data.data };

    const err = data.error ?? {};
    const code = err.code ?? '';
    const message = err.message || `The gateway answered with HTTP ${res.status}.`;
    const extra = { status: res.status, code, field: err.field ?? null };
    if (res.status === 429) throw new GatewayError('rate_limited', message, { ...extra, retryAfterSec: parseRetryAfter(res.headers.get('Retry-After')) ?? 30 });
    if (code === 'phone_not_approved') throw new GatewayError('phone_not_approved', message, extra);
    if (code === 'amount_exceeds_key_cap') throw new GatewayError('over_cap', message, extra);
    if (code === 'idempotency_conflict') throw new GatewayError('idempotency_conflict', message, extra);
    if (code === 'reference_pending') throw new GatewayError('reference_pending', message, extra);
    if (res.status === 401) throw new GatewayError('unauthorized', message, extra);
    if (res.status === 404) throw new GatewayError('not_found', message, extra);
    if (res.status === 400 || res.status === 422) throw new GatewayError('validation', message, extra);
    throw new GatewayError('server', message, extra);
  }

  return {
    /** The same Idempotency-Key with the same body returns the same payment, so a retry cannot send a second prompt. */
    async createPayment(input, idempotencyKey) {
      const r = await call('/v1/payments', { method: 'POST', body: input, headers: { 'Idempotency-Key': idempotencyKey } });
      return { payment: toPayment(r.data), replayed: r.status === 200 };
    },
    async getPayment(id) {
      return toPayment((await call(`/v1/payments/${encodeURIComponent(id)}`)).data);
    },
    async listByReference(reference) {
      const r = await call(`/v1/payments?reference=${encodeURIComponent(reference)}&limit=20`);
      return (r.data.items ?? []).map(toPayment);
    },
  };
}

/** One key per request, 8 to 128 printable characters. */
export function newIdempotencyKey() {
  const c = globalThis.crypto;
  if (c && typeof c.randomUUID === 'function') return `chama-${c.randomUUID()}`;
  const bytes = new Uint8Array(16);
  c.getRandomValues(bytes);
  return `chama-${Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')}`;
}

/** Plain words for a request the gateway refused or could not take. Nothing was posted in any of these cases. */
export function sendFailure(err, provider) {
  const where = provider === 'sandbox' ? 'the Safaricom sandbox gateway' : 'the mock gateway';
  switch (err.kind) {
    case 'rate_limited': return `${where} is rate limiting this demo, so no prompt was sent. Wait ${err.retryAfterSec ?? 30} seconds and try again.`;
    case 'over_cap': return `${where} refused the amount as over the limit for the public demo key, so no prompt was sent.`;
    case 'phone_not_approved': return 'This sandbox only accepts approved phone numbers and that one is not on its list, so no prompt was sent. The mock gateway accepts any number.';
    case 'validation': return `${where} did not accept the details${err.field ? ` (${err.field})` : ''}: ${err.message}. No prompt was sent.`;
    case 'unreachable': return `We could not reach ${where}. No prompt is known to have been sent.`;
    default: return `${where} gave no usable answer. No prompt is known to have been sent.`;
  }
}
