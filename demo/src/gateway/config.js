// Where the live payments gateway is, and the key this browser page uses to call it.
//
// A static page cannot keep a secret: anything shipped here is readable by every visitor. The key below is
// the gateway's PUBLISHABLE demo key. It is public by design and can only create sandbox payments up to a
// small cap for the demo merchant, and read those payments. It cannot refund and has no secret-key powers.
// The Laravel app never uses it: that app holds a secret key in its own environment (GATEWAY_SECRET_KEY).

/** The default: a deterministic MOCK of Daraja. It never contacts Safaricom or a phone, and no money moves. */
export const MOCK = {
  id: 'mock',
  label: 'Mock gateway',
  url: 'https://mpesa-gateway.victorwambua004.workers.dev',
  key: 'pk_sandbox_duka_demo_4f9c2a7e',
  capKes: 1000,
  /** The gateway marks a prompt timed out after 90 s and settles it a little later. */
  windowMs: 150_000,
  backoffMs: [1_500, 1_500, 2_000, 3_000, 4_000, 5_000],
};

/**
 * The second deployment, opt-in only. It talks to Safaricom's real Daraja sandbox and sends a real prompt to a
 * real phone. Its public key is capped at KES 100 a payment, so the demo sends a flat KES 1 test charge.
 */
export const SANDBOX = {
  id: 'sandbox',
  label: 'Safaricom sandbox',
  url: 'https://gateway-sbx.victorwambua004.workers.dev',
  key: 'pk_sandbox_duka_demo_4f9c2a7e',
  capKes: 100,
  chargeKes: 1,
  /** A real prompt takes a person tens of seconds, and the gateway times it out after 150 s. */
  windowMs: 210_000,
  backoffMs: [2_000, 2_000, 3_000, 4_000, 5_000],
};

export const PROVIDERS = { mock: MOCK, sandbox: SANDBOX };

/** After a timeout we keep watching this long: a late success moves it to "needs a person". */
export const LATE_WATCH_MS = 30_000;

/** The scenarios the mock gateway can play (GET /v1/config lists them). The sandbox accepts none. */
export const SCENARIOS = [
  { value: 'success', label: 'Approves with the right PIN' },
  { value: 'wrong_pin', label: 'Enters the wrong PIN' },
  { value: 'insufficient_funds', label: 'Has too little balance' },
  { value: 'cancelled_by_user', label: 'Cancels the prompt' },
  { value: 'timeout_no_callback', label: 'Never answers (times out)' },
  { value: 'duplicate_callback', label: 'Approves, and M-Pesa tells us twice' },
  { value: 'late_success', label: 'Answers after the deadline (late success)' },
  { value: 'callback_then_query_disagree', label: 'Approves, but the status check disagrees' },
];
