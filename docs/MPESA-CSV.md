# M-Pesa statement CSV format

Chama Ledger imports payments from a plain CSV file. This is a deliberately simple format that a treasurer
can produce from a paybill or till statement in a spreadsheet in a minute. It is **not** Safaricom's native
export format, and nothing here calls a Safaricom API.

```csv
receipt,date,amount,phone,account_ref,payer_name
SAA1B2C3D4,2026-03-02 09:15:00,1000.00,0700 000 001,,Wanjiru Test
SAA1B2C3D5,2026-03-03 18:40:12,1000,254700000002,CHAMA-002,Achieng Demo
```

| Column | Required | Notes |
|---|---|---|
| `receipt` | yes | The M-Pesa transaction code. 6 to 20 letters or digits, stored upper-case. **Unique per chama: this is what makes imports idempotent.** |
| `date` | yes | `YYYY-MM-DD`, `YYYY-MM-DD HH:MM[:SS]`, `DD/MM/YYYY` or `DD/MM/YYYY HH:MM[:SS]`. Impossible dates such as 31/02/2026 are rejected, not rolled over. |
| `amount` | yes | Shillings, more than zero, at most two decimals. `1500`, `1,500.50` and `KES 1,500` all work. Parsed from the text, never through a float. |
| `phone` | no | Any common spelling of a Kenyan mobile: `0700 000 001`, `0700000001`, `254700000001`, `+254700000001`. |
| `account_ref` | no | What the payer typed as the account number. `CHAMA-<member no>` is recognised (`CHAMA-012`, `chama 12` and `CHAMA_012` all point at member 12). |
| `payer_name` | no | Used only to suggest members in the unmatched queue. Never used to book money. |

Rules:

* Header names are case-insensitive; a UTF-8 byte-order mark and blank lines are ignored.
* A line that cannot be read is reported with its line number and skipped. The rest of the file is still imported.
* At most 5,000 rows and 1 MB per file.

## Matching

1. **Phone.** The normalised number equals exactly one active member's number: matched by `phone`.
2. **Reference.** Otherwise the reference follows `CHAMA-<member no>`: matched by `account_ref`.
3. If phone and reference both match but to *different* members (for example a husband paying for his wife),
   or a phone number is shared by two members, the payment is **not** guessed: it goes to the unmatched queue.
4. Anything else goes to the unmatched queue. The cash is already in the books as *unidentified receipts*;
   a treasurer assigns it to a member (the money moves from unidentified receipts to that member's savings)
   or sets it aside with a reason.

## Re-uploading

A receipt number is recorded once. Uploading the same file again, or a file that overlaps an earlier one,
skips every receipt already seen and reports how many were duplicates. No payment is ever counted twice.
