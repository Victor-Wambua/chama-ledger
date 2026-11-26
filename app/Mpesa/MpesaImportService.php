<?php

declare(strict_types=1);

namespace App\Mpesa;

use App\Contributions\ContributionService;
use App\Enums\AccountCode;
use App\Enums\MpesaStatus;
use App\Ledger\LedgerException;
use App\Ledger\LedgerService;
use App\Ledger\Line;
use App\Models\Chama;
use App\Models\Contribution;
use App\Models\Member;
use App\Models\MpesaImport;
use App\Models\MpesaTransaction;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class MpesaImportService
{
    public function __construct(
        private readonly StatementParser $parser,
        private readonly MemberMatcher $matcher,
        private readonly ContributionService $contributions,
        private readonly LedgerService $ledger,
    ) {}

    /**
     * Import a statement. Safe to run twice on the same file, or on overlapping
     * files: a receipt number is recorded once, ever, and repeats are counted
     * as duplicates and skipped.
     *
     * Every payment hits the ledger at once. Matched payments become savings
     * contributions; unmatched ones wait in "unidentified receipts" until a
     * person resolves them, so the cash is never lost or counted twice.
     */
    public function import(Chama $chama, string $filename, string $csv, ?User $by = null): MpesaImport
    {
        $parsed = $this->parser->parse($csv);

        return DB::transaction(function () use ($chama, $filename, $csv, $by, $parsed): MpesaImport {
            $import = MpesaImport::query()->create([
                'chama_id' => $chama->id,
                'filename' => mb_substr($filename, 0, 200),
                'sha256' => hash('sha256', $csv),
                'rows_total' => $parsed->totalLines,
                'rows_invalid' => count($parsed->errors),
                'errors' => array_slice($parsed->errors, 0, 50),
                'uploaded_by' => $by?->id,
            ]);

            $new = $duplicate = $matched = 0;
            foreach ($parsed->rows as $row) {
                $result = $this->ingest($chama, $import, $row, $by);
                if ($result === null) {
                    $duplicate++;

                    continue;
                }
                $new++;
                $matched += $result->status === MpesaStatus::Matched ? 1 : 0;
            }

            $import->update(['rows_new' => $new, 'rows_duplicate' => $duplicate, 'rows_matched' => $matched]);

            return $import;
        });
    }

    /** A person assigns an unmatched payment to a member. */
    public function resolve(MpesaTransaction $tx, Member $member, ?User $by = null): MpesaTransaction
    {
        return DB::transaction(function () use ($tx, $member, $by): MpesaTransaction {
            $tx = MpesaTransaction::query()->lockForUpdate()->findOrFail($tx->id);
            $chama = Chama::query()->findOrFail($tx->chama_id);

            if ($tx->status !== MpesaStatus::Unmatched) {
                throw new LedgerException('This payment has already been dealt with.');
            }
            if ($member->chama_id !== $chama->id || ! $member->active) {
                throw new LedgerException('Choose an active member of this chama.');
            }

            $this->contributions->record(
                $chama, $member, $tx->amount(), $tx->paid_at, method: 'mpesa', reference: $tx->receipt, by: $by,
                debit: AccountCode::UnidentifiedReceipts, mpesaTransactionId: $tx->id,
            );

            $tx->update(['status' => MpesaStatus::Matched, 'match_method' => 'manual', 'member_id' => $member->id, 'resolved_by' => $by?->id, 'note' => null]);

            return $tx;
        });
    }

    /** Set a payment aside (not a chama payment, or to be refunded). The money stays visible as unidentified. */
    public function ignore(MpesaTransaction $tx, string $reason, ?User $by = null): MpesaTransaction
    {
        if ($tx->status !== MpesaStatus::Unmatched) {
            throw new LedgerException('This payment has already been dealt with.');
        }
        $tx->update(['status' => MpesaStatus::Ignored, 'note' => $reason, 'resolved_by' => $by?->id]);

        return $tx;
    }

    private function ingest(Chama $chama, MpesaImport $import, StatementRow $row, ?User $by): ?MpesaTransaction
    {
        if (MpesaTransaction::query()->where('chama_id', $chama->id)->where('receipt', $row->receipt)->exists()) {
            return null;
        }

        $match = $this->matcher->match($chama, $row->phone, $row->accountRef);

        try {
            return DB::transaction(function () use ($chama, $import, $row, $match, $by): MpesaTransaction {
                $isMatch = $match->member !== null;
                if ($match->member !== null) {
                    $contributions = $this->contributions->record(
                        $chama, $match->member, $row->amount, $row->paidAt, method: 'mpesa', reference: $row->receipt, by: $by,
                    );
                    $entryId = (int) $contributions->first()->journal_entry_id;
                } else {
                    $entryId = (int) $this->ledger->post($chama, $row->paidAt, "M-Pesa {$row->receipt}: unidentified payment", [
                        Line::debit(AccountCode::Cash, $row->amount),
                        Line::credit(AccountCode::UnidentifiedReceipts, $row->amount),
                    ], by: $by)->id;
                }

                $tx = MpesaTransaction::query()->create([
                    'chama_id' => $chama->id,
                    'import_id' => $import->id,
                    'receipt' => $row->receipt,
                    'paid_at' => $row->paidAt,
                    'amount_cents' => $row->amount->cents,
                    'phone' => $row->phone,
                    'account_ref' => $row->accountRef,
                    'payer_name' => $row->payerName,
                    'status' => $match->isMatch() ? MpesaStatus::Matched : MpesaStatus::Unmatched,
                    'match_method' => $match->method,
                    'member_id' => $match->member?->id,
                    'note' => $match->note,
                    'receipt_entry_id' => $entryId,
                ]);

                if ($isMatch) {
                    Contribution::query()->where('journal_entry_id', $entryId)->update(['mpesa_transaction_id' => $tx->id]);
                }

                return $tx;
            });
        } catch (UniqueConstraintViolationException) {
            return null; // lost a race with another import of the same receipt
        }
    }
}
