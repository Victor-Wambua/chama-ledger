<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\MpesaStatus;
use App\Enums\PaymentRequestStatus;
use App\Ledger\LedgerException;
use App\Models\Chama;
use App\Models\Member;
use App\Models\MpesaImport;
use App\Models\MpesaTransaction;
use App\Models\PaymentRequest;
use App\Mpesa\MemberMatcher;
use App\Mpesa\MpesaImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use InvalidArgumentException;

class MpesaController extends Controller
{
    public function index(Chama $chama): View
    {
        Gate::authorize('see-books');

        return view('mpesa.index', [
            'imports' => MpesaImport::query()->where('chama_id', $chama->id)->orderByDesc('id')->limit(15)->get(),
            'recent' => MpesaTransaction::query()->with('member')->where('chama_id', $chama->id)->orderByDesc('paid_at')->limit(30)->get(),
            'unmatchedCount' => MpesaTransaction::query()->where('chama_id', $chama->id)->where('status', MpesaStatus::Unmatched->value)->count(),
            'reviewCount' => PaymentRequest::query()->where('chama_id', $chama->id)->where('status', PaymentRequestStatus::Review->value)->count(),
        ]);
    }

    public function import(Request $request, Chama $chama, MpesaImportService $svc): RedirectResponse
    {
        Gate::authorize('record-money');
        $request->validate(['statement' => ['required', 'file', 'max:1024', 'mimes:csv,txt']]);

        $file = $request->file('statement');
        try {
            $import = $svc->import($chama, $file->getClientOriginalName(), (string) file_get_contents($file->getRealPath()), $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $msg = "Imported {$import->rows_new} new payment(s): {$import->rows_matched} matched, ".($import->rows_new - $import->rows_matched).' to review.';
        if ($import->rows_duplicate) {
            $msg .= " {$import->rows_duplicate} already imported before (skipped).";
        }
        if ($import->rows_invalid) {
            $msg .= " {$import->rows_invalid} line(s) could not be read.";
        }

        return redirect()->route('mpesa.index')->with('status', $msg);
    }

    public function unmatched(Chama $chama, MemberMatcher $matcher): View
    {
        Gate::authorize('see-books');

        $queue = MpesaTransaction::query()->where('chama_id', $chama->id)->where('status', MpesaStatus::Unmatched->value)->orderBy('paid_at')->get();

        return view('mpesa.unmatched', [
            'queue' => $queue->map(fn (MpesaTransaction $t) => ['tx' => $t, 'suggestions' => $matcher->suggest($chama, $t->payer_name)]),
            'members' => Member::query()->where('chama_id', $chama->id)->where('active', true)->orderBy('member_no')->get(),
            'reviews' => PaymentRequest::query()->with('member')->where('chama_id', $chama->id)->where('status', PaymentRequestStatus::Review->value)->orderBy('id')->get(),
        ]);
    }

    public function resolve(Request $request, Chama $chama, MpesaTransaction $tx, MpesaImportService $svc): RedirectResponse
    {
        Gate::authorize('record-money');
        $d = $request->validate(['member_id' => ['required', 'integer']]);
        $member = Member::query()->where('chama_id', $chama->id)->findOrFail($d['member_id']);

        try {
            $svc->resolve($tx, $member, $request->user());
        } catch (LedgerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "Payment {$tx->receipt} credited to {$member->name}.");
    }

    public function ignore(Request $request, MpesaTransaction $tx, MpesaImportService $svc): RedirectResponse
    {
        Gate::authorize('record-money');
        $d = $request->validate(['reason' => ['required', 'string', 'max:160']]);

        try {
            $svc->ignore($tx, $d['reason'], $request->user());
        } catch (LedgerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', "Payment {$tx->receipt} set aside.");
    }
}
