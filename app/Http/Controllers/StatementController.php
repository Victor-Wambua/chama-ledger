<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Chama;
use App\Models\Member;
use App\Reports\StatementBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class StatementController extends Controller
{
    public function mine(Request $request, Chama $chama, StatementBuilder $builder): View
    {
        return $this->render($chama, $request->user()->member, $builder);
    }

    public function show(Chama $chama, Member $member, StatementBuilder $builder): View
    {
        Gate::authorize('viewStatement', $member);

        return $this->render($chama, $member, $builder);
    }

    private function render(Chama $chama, Member $member, StatementBuilder $builder): View
    {
        $today = CarbonImmutable::today();

        return view('statement.show', ['subject' => $member, 'today' => $today, 's' => $builder->build($chama, $member, $today)]);
    }
}
