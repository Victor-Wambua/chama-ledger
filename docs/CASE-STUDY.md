# Case study: Chama Ledger

## The problem

A chama is a savings group, usually a dozen to a few dozen people who put money in every month and lend it to each
other. In Kenya there are a great many of them. Most keep their books the same way: a WhatsApp group for
announcements and a spreadsheet, or an exercise book, held by one treasurer.

That works until it doesn't. A member says she paid in March, the treasurer's sheet says she didn't, and the only
evidence is a screenshot. Loan interest is worked out in the treasurer's head, so two borrowers on the same terms owe
different amounts. A member who wants to know her own balance has to ask. And when the treasurer moves away, falls
ill or falls out with the group, the history goes with her phone.

I work on the systems behind the money for a children's charity, so I know this problem from the other side: a small organisation whose records are only as good as one person's diligence. I wanted to see how much proper accounting discipline fits in a tool small enough for a village group to use on a phone.

## Goals and non-goals

Goals: one record every member can read; no silent edits; loan maths that is the same every time and that a member can
check by hand; two people involved in every decision to lend; M-Pesa payments reconciled without double-counting.

Non-goals: a payments product (it never moves real money), multi-tenant SaaS, regulatory reporting, or replacing a
SACCO's core banking. It is a ledger and a workflow, not a wallet.

## What I built

A Laravel app (Blade, Tailwind, a little Alpine, SQLite, Pest) for one chama at a time. It has contributions, fines,
loans, a merry-go-round rotation, expenses, minutes, an M-Pesa CSV import, member statements and a group-books page
anyone in the chama can open. It ships with a generator that builds a synthetic chama of 24 invented members and 18
months of history, so every screen has something real-looking on it.

![Dashboard with the contribution heat-grid](screenshots/dashboard.png)

## Design decisions and trade-offs

**1. Double-entry for a village-sized problem.** The obvious design is a `contributions` table, a `loans` table and
some `SUM()` queries. I chose a proper ledger instead: accounts, journal entries, and lines that must balance. It looks
like overkill until the first dispute. With a ledger, "where did the money go?" has an answer that can be checked: the
trial balance must net to zero, and a test throws thousands of random postings at it to make sure it always does. It
also gave me an honest home for awkward cases. An M-Pesa payment nobody can identify is real cash; it sits in an
*unidentified receipts* liability until a person assigns it, so the cash position stays right while the member
balance stays honest.
The cost is conceptual weight, which I hid: members only see "debit" and "credit" on the ledger page.

**2. Immutability enforced where it can't be bypassed.** Eloquent model guards refuse `update()` and `delete()` on
journal rows, but a guard in PHP only protects against the PHP I wrote. So SQLite triggers refuse `UPDATE` and `DELETE`
on both tables, reject lines with two sides or neither, and check at the last declared line of an entry that debits
equal credits. Tests try raw SQL and expect the database to say no. The alternative, trusting the application layer,
is the usual choice and is fine until someone opens a console. The trade-off is that the triggers are SQLite-specific.
Corrections are reversing entries: the original stays, a mirror image sits next to it, and the contribution or expense
is marked voided. An entry can be reversed once, and a reversal cannot be reversed.

**3. Rounding that never loses a cent.** All amounts are integer cents and there is a `Money` value object. Interest is
rounded half-up in integer arithmetic. Principal is never rounded at all: it is divided with a `split()` that gives the
last instalment whatever the earlier ones could not carry. For flat loans, total interest is computed once
(principal × rate × months) and split the same way, rather than rounded per month. For reducing-balance loans the
instalment is the standard equal payment, rounded once; each month's interest is on the running balance, and the final
instalment clears the exact remainder, so it can differ from the others by a few cents. I checked this against
hand-computed fixtures, and a randomised test builds 400 loans with arbitrary amounts, terms, rates and both methods and
asserts that the principal always sums to the amount lent. The one thing I had to decide, not derive, was the
allocation order of a repayment: oldest instalment first, and within an instalment penalty, then interest, then
principal. The alternative, applying all penalties then all interest across the whole loan, would let a prepayment eat
interest on instalments that are not due yet. Early settlement is therefore a separate, explicit operation: principal,
penalties, interest to date and for the current month, and later interest waived.

**4. The two-person rule and the trust model.** A loan needs approvals from two distinct officials, the borrower can
never be one of them (even if the borrower is the treasurer), and only the treasurer can pay out, never to herself.
The rule lives in the loan service as well as in the policy that drives the UI, so a controller bug can't bypass it.
This is a safeguard against one person acting alone, not against collusion: a chairperson and a treasurer who agree
can still lend to a friend. What the system adds is that it is visible. The approvals, who gave them and when are on
the loan, and every shilling that moved is in the ledger every member can read.

**5. Reconciling M-Pesa without guessing.** The importer accepts a simple CSV and treats the receipt number as the
identity of a payment (unique per chama), so uploading the same file twice, or overlapping files, is harmless. Matching
is deliberately conservative: an exact normalised phone number, then a `CHAMA-<member no>` reference. If the two
disagree, or a number is shared, it does not choose; a husband paying for his wife is exactly the case where a clever
guess books money to the wrong person. Payer names are used only to *suggest* members in the review queue. I think a
wrong silent match is worse than a short queue. The cost is more manual work for the treasurer, which the queue UI tries
to make quick.

**6. Allocating a payment across months.** A member who pays KES 4,500 after missing two months of KES 1,500 should not look "paid" for this month and still be fined for the earlier ones. Savings payments fill the oldest shortfall first; what is left counts for the month the money arrived. One payment is one journal entry however many months it covers. The late-fine command asks how much was paid for a month *by the end of its grace period*, and a unique index (one fine per member per month) makes it safe to run daily.

## How it's kept correct and safe

* **Tests:** 173 Pest tests, including the hand-computed loan fixtures, randomised property tests for the ledger,
  `Money` and the schedules, raw-SQL attacks on the triggers, and HTTP tests for the policies and main flows. The
  demo generator is itself a test: its 18 months of activity must pass the ledger self-check.
* **Static checks:** Larastan at level 6 and Pint, in CI.
* **Authorisation:** role gates and policies, plus route bindings that scope every record to the signed-in member's
  chama, so guessing an id returns 404.
* **Input:** amounts are validated and parsed from text, never via floats; uploads are size- and type-limited; output
  is escaped by Blade; security headers and a content security policy are set.
* **Failure modes handled on purpose:** unbalanced entries, double reversal, paying out an incomplete merry-go-round pot,
  lending more cash than the group holds, repaying more than is owed, a statement with bad lines.
* **Not verified:** I have not measured test coverage (no coverage driver on my machine). The scheduler runs the
  commands in tests but I have not left it running for weeks.

## What I'd do differently, and what's next

I'd start the loan allocation rules from conversations with real treasurers; I chose conventions that seemed
sensible and wrote them down, but real groups vary (some charge penalties monthly, some forgive them at the AGM).
They should be settings, not code. The ledger triggers tie me to SQLite; if this grew I'd write the PostgreSQL
equivalents and test them in CI. Next I'd want: a Daraja C2B callback so payments arrive without a CSV, a real SMS
gateway behind the existing interface, end-of-cycle share-out, and a PWA front end.

**What a real rollout would need.**

* *Data protection.* A chama's books are personal data about identifiable people (names, phone numbers, who owes what).
  Under the Kenya Data Protection Act, 2019 the group or whoever runs the service is a data controller or processor:
  register with the Office of the Data Protection Commissioner where required, publish a plain-language privacy
  notice, collect only what is needed, and make a member's statement available to them on request. The group-books page
  currently shows names on cashbook lines; whether a chama wants that is a decision for the members, not a default.
* *Hosting.* Somewhere with backups that have been restore-tested, TLS, and a place for the SQLite file (or a move to
  PostgreSQL) that is not a developer laptop. Data residency expectations in the Act matter if member data leaves Kenya.
* *Access.* Password reset, two-factor sign-in for officials, and a review of who holds which role.
* *SMS costs.* Receipts and reminders cost a few shillings each; across 24 members that is cheap but not free, so the chama should choose what is sent. WhatsApp has its own template rules and fees.
* *Safaricom.* Paybill or till onboarding, and the Daraja API terms, before anything is automated.

## Status

A portfolio build. It runs locally on synthetic data. Mocked or absent: all M-Pesa connectivity (CSV import only, in a
format I defined), the SMS and WhatsApp channels (log stubs, clearly labelled, never sent), and any real users or
deployment. Test coverage percentage is unmeasured.
