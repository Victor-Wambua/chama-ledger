# Chama Ledger

**Books for chamas: a double-entry ledger, loans, merry-go-round turns and M-Pesa statement import, built on Laravel.**

[![CI](https://github.com/Victor-Wambua/chama-ledger/actions/workflows/ci.yml/badge.svg)](https://github.com/Victor-Wambua/chama-ledger/actions/workflows/ci.yml)
![License: MIT](https://img.shields.io/badge/license-MIT-green.svg)
![Laravel 13](https://img.shields.io/badge/Laravel-13-red.svg)
![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777bb3.svg)
![SQLite](https://img.shields.io/badge/SQLite-003b57.svg)

**[Live demo](https://victor-wambua.github.io/chama-ledger/)**: the books, loans, merry-go-round, M-Pesa import and M-Pesa prompt requests running in your browser on invented data (a JavaScript port of the domain logic, tested against this PHP code).

> **Status: portfolio build.** It runs locally with synthetic sample data ("Tumaini Women's Chama": 24 invented members).
> It is not deployed anywhere and has no real users. Out of the box nothing here talks to M-Pesa, an SMS provider or WhatsApp.
> The one optional exception is the [M-Pesa prompt](#live-gateway) feature, which talks to a payments gateway you point it at.

![Dashboard: cash position, savings, loans out, and the contribution heat-grid](docs/screenshots/dashboard.png)

## The problem

Millions of Kenyans save in chamas. The books usually live in a WhatsApp group and an Excel sheet kept by one
treasurer. Contributions get disputed. Loan interest is worked out by hand and gets it wrong. Members cannot see
their own statement. When the treasurer leaves, the history leaves with them.

Chama Ledger replaces the notebook with one record that every member can see, that nobody can quietly edit, and that
still makes sense in five years.

## What it does

* **Double-entry ledger.** Every shilling moves through balanced journal entries. Entries are immutable: mistakes are
  fixed by reversing entries, never by editing. A database trigger enforces this, so even a raw SQL session cannot break it.
* **Money in integer cents.** A `Money` value object everywhere; no floats on any money path.
* **Contributions** with expected-versus-paid per month, an arrears-first allocation rule, and automatic late fines from a scheduled command.
* **Loans** from the group fund: apply, approval by two officials (never the borrower), payout by the treasurer, a
  generated schedule (flat or reducing balance), repayments allocated penalty, then interest, then principal, early
  settlement, late penalties and a default flag.
* **Merry-go-round.** A drawn rotation, a pot that must be full before it pays out, in-order payouts, and swap requests the chairperson decides.
* **M-Pesa statement import.** Upload a CSV; members are matched by phone, then by `CHAMA-<member no>`; the rest wait in an
  unmatched queue. Re-uploading never double-counts ([format](docs/MPESA-CSV.md)).
* **Contribution by M-Pesa prompt.** The treasurer asks a member to pay from their phone. The contribution is posted
  to the ledger only when a payments gateway reports the payment as succeeded, and only once ([details](#live-gateway)).
* **Fines, expenses, meeting minutes** with attendance and resolutions.
* **Member self-service.** A personal statement with a print stylesheet (browser "Save as PDF"), plus a group-books page
  every member can open: cashbook, trial balance, upcoming payouts.
* **Notifications** through Laravel notifications to the mail log, with SMS and WhatsApp channels that are **labelled stubs**.
* **Roles** (chairperson, treasurer, secretary, member) enforced with gates and policies, and records scoped to the member's own chama.
* Mobile-first, dark mode, keyboard-friendly forms, print-friendly statements, no external fonts or CDNs.

| Loan in arrears | M-Pesa unmatched queue |
|---|---|
| ![A loan behind on repayments](docs/screenshots/loan-in-arrears.png) | ![Unmatched M-Pesa payments with name suggestions](docs/screenshots/mpesa-unmatched.png) |

| Member statement | On a phone | Group books (dark) |
|---|---|---|
| ![Member statement](docs/screenshots/member-statement.png) | ![Mobile dashboard](docs/screenshots/mobile-dashboard.png) | ![Group books in dark mode](docs/screenshots/group-books-dark.png) |

## Live demo

**https://victor-wambua.github.io/chama-ledger/** is a static page (GitHub Pages) that runs in your browser on invented data. Nothing is sent anywhere, with one exception: the *Request by M-Pesa* page calls a payments gateway when you press Send (see [Live gateway](#live-gateway)).

* **How it works.** A Laravel app cannot run on static hosting, so `demo/` holds a **JavaScript port** of the domain logic: `Money`, the ledger, contribution allocation, loan schedules and repayments, the approval rules, the rotation (including PHP's seeded `mt_rand` draw), the M-Pesa parser, matcher and idempotent import, and the rule for booking a contribution that was requested with an M-Pesa prompt. It is not the PHP code running in the browser.
* **Why the port can be trusted.** `tests/Feature/DemoParityTest.php` runs the real PHP services over scripted scenarios and compares the output with `demo/test/vectors.json`; `npm test` in `demo/` runs the port against the same vectors (every journal line, balance, schedule and error message). CI runs both, plus a headless-browser smoke test.
* **Simulated or missing.** The database (state lives in your browser's local storage), sign-in (you choose who you act as), the immutability triggers, fines, expenses, minutes and notifications.
* **Try it.** Record a contribution and watch arrears clear first; approve a loan as two different officials and pay it out as the treasurer; pay out a merry-go-round round; import the sample statement twice; request a contribution by M-Pesa from the mock gateway and pick "answers after the deadline" to see a payment held for a person instead of posted.
* **After changing PHP behaviour**, regenerate the vectors with `WRITE_DEMO_VECTORS=1 vendor/bin/pest tests/Feature/DemoParityTest.php`, update the port, then run `npm test` in `demo/`. Serve it locally with `node demo/serve.mjs`.

| Overview | Loan schedule |
|---|---|
| ![Demo overview](docs/screenshots/demo-overview.png) | ![Loan with an overdue instalment](docs/screenshots/demo-loan-schedule.png) |

| M-Pesa import | On a phone |
|---|---|
| ![Importing the sample statement](docs/screenshots/demo-mpesa-import.png) | ![Books on a phone](docs/screenshots/demo-books-mobile.png) |

| Request by M-Pesa (mock gateway) | A payment the gateway is holding |
|---|---|
| ![A request posted to the books and one held](docs/screenshots/demo-prompt.png) | ![Why it is held and what to do](docs/screenshots/demo-prompt-held.png) |

## Live gateway

Contributions can be collected with an M-Pesa prompt through a separate payments gateway,
[mpesa-gateway](https://github.com/Victor-Wambua/mpesa-gateway). **What is real:** the gateway, its own ledger, its
idempotency, and its checking of a success callback against Safaricom's status query before it reports `succeeded`.
**What is simulated:** by default the gateway is a *mock* of Daraja, so there is no real prompt and no money moves.
This repository only ever calls the gateway; it does not talk to Safaricom itself.

How a request flows in the Laravel app:

1. The treasurer picks a member, a whole-shilling amount and optionally a month (**M-Pesa > Request by prompt**).
   A `payment_requests` row is created with the reference `CONTRIB-<id>` and the prompt is sent through the
   `MpesaPromptService` interface. Nothing is posted.
2. `php artisan chama:reconcile-payments` (scheduled every minute, or "Check now" on the page) polls the gateway.
3. Only a gateway status of `succeeded`, with a matching reference and amount and a receipt number, posts the
   contribution, through the same `ContributionService::record()` as every other payment, so arrears-first allocation is
   unchanged. The row is locked, the gateway payment id is unique, and the receipt is recorded in `mpesa_transactions`,
   whose `(chama, receipt)` uniqueness is the same rule the statement import uses. Polling twice, or pasting a
   statement line with the same receipt (before or after), cannot post it twice.
4. `needs_review`, a late success, or the callback and status check disagreeing are never posted. They appear on the
   **Unmatched payments** page with a plain reason and next steps (check the statement, import it, or set it aside).
5. Failed, cancelled and timed-out prompts leave the ledger untouched. A timed-out prompt is watched for 30 more
   minutes, and a late success is held for a person.

Configuration is `GATEWAY_URL` and `GATEWAY_SECRET_KEY` in `.env` (see `.env.example`). The key is a *secret* key for your
own gateway deployment and lives only in the server environment. With either empty, the page says prompts are not set up
and sends nothing. Tests use a fake service and `Http::preventStrayRequests()`, so no test or CI run reaches a gateway.

**The browser demo** has the same flow on its *Request by M-Pesa* page, calling the gateway straight from your browser with
the gateway's public demo key (a static page cannot keep a secret). Nothing else is sent: the amount, the member's
invented phone number and the request reference.

* **Mock gateway (default).** Pick what the simulated customer does: approves, wrong PIN, cancels, never answers, answers
  after the deadline, and so on. Only a success posts to the demo books.
* **Safaricom sandbox (opt-in).** This sends a real prompt to the number you enter, so it sits behind an acknowledgement
  that is never remembered and no number is pre-filled. Whether approving it debits a real wallet has not been checked.
  The sandbox key is capped at KES 100, so the charge is a flat **KES 1** that stands in for the contribution. A success
  is recorded as a sandbox test, listed apart from the chama's books and never posted to its balances.

What the real Safaricom sandbox has been seen to do through the gateway (observed on 2026-11-28, not an official
promise): it accepted the STK Push request, sent a real prompt to the owner's own phone, reported a cancelled prompt
(result code 1032) and an unanswered one (1037), and two KES 1 payments were completed with a PIN. That is a small
sample. The CI and Pages checks never call the sandbox.

## Quick start

You need PHP 8.4 with the `sqlite3`, `mbstring`, `intl` and `bcmath` extensions, Composer, and Node 22 or 24.

```bash
git clone https://github.com/Victor-Wambua/chama-ledger.git
cd chama-ledger
composer setup          # installs deps, creates .env and the SQLite file, migrates, builds assets, loads demo data
php artisan serve       # http://localhost:8000
```

Open the app. The login page has one-click buttons for the chairperson, treasurer, secretary and an ordinary member.
Or sign in with `wanjiru.kamau@tumaini.example` (chairperson), `achieng.otieno@tumaini.example` (treasurer) or
`njeri.mutua@tumaini.example` (secretary), password `demo-password`.

`composer setup` runs these steps, which you can also run by hand:

```bash
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate --force
npm ci && npm run build
php artisan chama:demo          # 24 members, 18 months of history; add --fresh to start over
```

The demo has loans in several states (settled, active, one in arrears, one waiting for approval, one approved
and waiting for payout), three M-Pesa payments in the unmatched queue and a pending merry-go-round swap, so every
screen has something to show. It is generated relative to today's date, so dates always look current.

### Scheduled work

Late fines, loan penalties, default flags, instalment reminders and a ledger self-check run from the Laravel scheduler.
Locally: `php artisan schedule:work`. In production, the usual `* * * * * php artisan schedule:run` cron line.
Each command can also be run by hand and takes `--date=YYYY-MM-DD`:

```bash
php artisan chama:apply-late-fines --date=2026-03-16
php artisan chama:loan-checks
php artisan ledger:verify
php artisan chama:reconcile-payments   # polls the gateway for M-Pesa prompts still waiting; scheduled every minute
```

## How it works

```mermaid
flowchart LR
    UI[Blade + Alpine UI] --> C[Controllers<br/>validate input, authorise]
    C --> S[Domain services<br/>Contributions · Loans · Fines · Rotation · Mpesa · Expenses]
    S --> L[LedgerService.post / reverse]
    L --> DB[(SQLite<br/>journal_entries, journal_lines)]
    DB -. triggers: no UPDATE/DELETE,<br/>entry must balance .-> DB
    S --> N[Notifier] --> CH[mail log · SMS stub · WhatsApp stub]
    SCH[Scheduler] --> S
```

Every business action ends in one call to `LedgerService::post()`, which takes a list of debit and credit lines and
refuses anything that does not balance. Operational tables (contributions, loan schedules, fines) describe *what
happened*; the ledger is the money. The member's savings, a loan's outstanding principal and the cash position are all
read from the ledger, and tests assert that they agree with the operational tables after every kind of action.

Key decisions (details in [docs/CASE-STUDY.md](docs/CASE-STUDY.md)):

* **Why double-entry for a village-sized problem:** the trial balance is a free, always-on integrity check.
* **Rounding:** interest is rounded half-up once per step; principal is split so the last instalment absorbs the remainder; no cent is ever created or lost.
* **Two-person rule:** two distinct officials must approve every loan, never the borrower, enforced in both the policy and the service.
* **Unmatched M-Pesa money is still booked**, to an "unidentified receipts" account, so the cash is never lost.

### Chart of accounts

| Code | Account | Type |
|---|---|---|
| 1000 | Cash and M-Pesa | Asset |
| 1100 | Loans receivable | Asset |
| 1200 | Fines receivable | Asset |
| 2000 | Member savings | Liability |
| 2100 | Merry-go-round pot | Liability |
| 2900 | Unidentified receipts | Liability |
| 4000 / 4100 | Loan interest income / Fines and penalties income | Income |
| 5000 | Group expenses | Expense |

Interest and loan penalties are recognised as income when received (cash basis); fines are recognised when imposed.

## Testing

```bash
composer test       # Pest: 235 tests, 33,268 assertions, all passing on my machine
composer lint       # Laravel Pint
composer analyse    # Larastan, level 6
composer check      # all three
```

What is covered:

* `Money`: parsing, rounding, `split` and `allocate` always add back to the total (randomised).
* Ledger: balanced entries, rejected unbalanced entries, model guards **and** raw-SQL attempts to UPDATE/DELETE hitting the triggers, reversal rules, sub-ledger balances, and a randomised property test (5 seeds, 150 random postings and reversals each) asserting the trial balance always nets to zero.
* Loan schedules against hand-computed fixtures for flat and reducing balance, plus 400 randomised loans proving principal sums exactly to the amount lent.
* Repayment allocation (penalty, interest, principal; oldest instalment first), early settlement, penalties, default flag, and loans receivable always equalling the schedule.
* Two-person rule and policies, over HTTP and in the service: no self-approval, no double votes, officials only, treasurer-only payout, cross-chama isolation.
* M-Pesa: parsing, matching rules, conflicts, idempotency across overlapping files, resolution and set-aside.
* M-Pesa prompts (against a fake gateway and a faked HTTP client): nothing posts until `succeeded`, a double poll posts once, a statement line with the same receipt cannot double-post in either order, held and late payments never post, failures leave the ledger alone, rate limits and lost answers, the command, and the web flow with its permissions.
* The browser demo: `npm test` in `demo/` runs 41 tests (the port against the PHP-generated vectors, including gateway-confirmed posting, plus the gateway client, polling and sandbox rules with every network call stubbed). The smoke test stubs both gateways with `page.route`.
* Late-fine command idempotency, merry-go-round rotation and swaps, main web flows, notifications, and the demo generator (its books must pass `ledger:verify`).

Coverage percentage: **not measured**. No PHP coverage driver (pcov or Xdebug) is installed on the machine I built this on.
CI runs on GitHub Actions: Pint, Larastan, Pest and a ledger check of the demo data.

## Project layout

```
app/
  Support/        Money, Phone, Period
  Ledger/         LedgerService, Line, TrialBalance, ChartOfAccounts
  Contributions/  ContributionService (allocation), ComplianceGrid (the heat-grid)
  Loans/          LoanScheduleCalculator, RepaymentAllocator, LoanService
  Fines/ Expenses/ Meetings/ Rotation/
  Mpesa/          StatementParser, MemberMatcher, MpesaImportService, PaymentRequestService
  Mpesa/Gateway/  the HTTP client for the payments gateway (behind App\Contracts\MpesaPromptService)
  Notifications/  messages, Notifier, SMS and WhatsApp stub channels
  Policies/ Http/ Console/ Reports/ Models/ Enums/
database/migrations/   includes the ledger triggers
database/seeders/      TumainiChamaSeeder (the synthetic chama)
resources/             Blade views, Tailwind CSS (v4) with design tokens, Alpine
tests/                 Unit/ and Feature/ (Pest)
demo/                  the static browser demo: JS port of the domain logic, its parity tests and smoke test
docs/                  CASE-STUDY.md, MPESA-CSV.md, screenshots/
```

## Configuration

| Setting | Where | Default |
|---|---|---|
| `DB_CONNECTION` | `.env` | `sqlite` (the ledger triggers are SQLite-specific) |
| `APP_TIMEZONE` | `.env` | `Africa/Nairobi` |
| `CHAMA_DEMO_LOGINS` | `.env` | `true` in `.env.example`, `false` otherwise. **Demo only.** Shows one-click sign-in. |
| `CHAMA_CHANNELS` | `.env` | `mail,sms`. Add `whatsapp` for the WhatsApp stub. SMS and WhatsApp only write to the log. |
| `MAIL_MAILER` | `.env` | `log` |
| `GATEWAY_URL`, `GATEWAY_SECRET_KEY` | `.env` | empty: M-Pesa prompts switched off. See [Live gateway](#live-gateway). The key is a secret: never commit it. |
| Chama rules (contribution, fines, loan rate and method, limits, approvals) | the **Rules** page, as chairperson | see the demo |

## Status and roadmap

Working: everything listed above, locally, on synthetic data.

Known limitations:

* No SMS or WhatsApp integration. M-Pesa prompts go through a separate gateway that has only been exercised against its mock and, for a handful of KES 1 payments, the Safaricom sandbox. The CSV format is my own simple one, not Safaricom's export.
* SQLite only. The immutability triggers would need rewriting for PostgreSQL or MySQL.
* No password-reset email or self-service profile; officials set passwords on the member form.
* One chama per signed-in user. There is no cross-chama admin, and no share-out (end-of-cycle distribution) calculation yet.
* Loan repayments cannot be reversed from the UI; contributions and expenses can.
* The group-books page shows member names on cashbook lines; a real rollout should make that a chama decision.

Next steps: a Daraja (C2B) callback so payments from outside a prompt arrive without a CSV; a real SMS gateway behind the existing `TextGateway`
interface; share-out at the end of a cycle; a read-only API for a PWA; PostgreSQL support.

---

Built by Victor Wambua. [Portfolio](https://victor-wambua.github.io/victor-portfolio/) · [case studies](https://github.com/Victor-Wambua/case-studies)
Licensed under the [MIT License](LICENSE).
