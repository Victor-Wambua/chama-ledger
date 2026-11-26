<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Ledger\LedgerService;
use App\Models\Chama;
use App\Models\JournalEntry;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class LedgerController extends Controller
{
    public function index(Chama $chama, LedgerService $ledger): View
    {
        Gate::authorize('see-books');

        return view('ledger.index', [
            'trial' => $ledger->trialBalance($chama),
            'problems' => $ledger->verify($chama),
            'entries' => JournalEntry::query()->with(['lines.account', 'lines.member', 'reversedBy'])
                ->where('chama_id', $chama->id)->orderByDesc('entry_date')->orderByDesc('id')->paginate(25),
        ]);
    }
}
