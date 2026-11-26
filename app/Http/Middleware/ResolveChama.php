<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Chama;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/** Every signed-in request belongs to exactly one member of exactly one chama. */
class ResolveChama
{
    public function handle(Request $request, Closure $next): Response
    {
        $member = $request->user()?->member;
        if ($member === null || ! $member->active) {
            abort(403, 'Your account is not linked to an active chama member.');
        }

        $chama = Chama::query()->findOrFail($member->chama_id);
        app()->instance(Chama::class, $chama);
        View::share(['chama' => $chama, 'me' => $member]);

        return $next($request);
    }
}
