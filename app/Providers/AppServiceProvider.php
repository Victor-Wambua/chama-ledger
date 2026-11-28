<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\MpesaPromptService;
use App\Contracts\TextGateway;
use App\Enums\Role;
use App\Ledger\LedgerService;
use App\Models\Contribution;
use App\Models\Expense;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\LoanRepayment;
use App\Models\Meeting;
use App\Models\Member;
use App\Models\MgrSlot;
use App\Models\MgrSwapRequest;
use App\Models\MpesaTransaction;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Mpesa\Gateway\HttpMpesaPromptService;
use App\Mpesa\Gateway\UnconfiguredPromptService;
use App\Notifications\Channels\LogTextGateway;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LedgerService::class);

        // Message delivery. Both are log STUBS; bind a real TextGateway here to send for real.
        $this->app->bind(TextGateway::class.'.sms', fn () => new LogTextGateway('SMS'));
        $this->app->bind(TextGateway::class.'.whatsapp', fn () => new LogTextGateway('WhatsApp'));

        // M-Pesa prompts go through the payments gateway when GATEWAY_URL and GATEWAY_SECRET_KEY are set.
        // Without them every call says so and sends nothing. Tests bind a fake and never reach the network.
        $this->app->bind(MpesaPromptService::class, function (): MpesaPromptService {
            $url = (string) config('services.mpesa_gateway.url');
            $key = (string) config('services.mpesa_gateway.secret_key');

            return $url !== '' && $key !== ''
                ? new HttpMpesaPromptService($url, $key, (int) config('services.mpesa_gateway.timeout', 10))
                : new UnconfiguredPromptService;
        });
    }

    public function boot(): void
    {
        // Dates never change underneath you: ->addDays() returns a new date instead of editing the original.
        Date::use(CarbonImmutable::class);

        // Journal entries remember what produced them, by a short stable name.
        Relation::morphMap([
            'contribution' => Contribution::class,
            'expense' => Expense::class,
            'fine' => Fine::class,
            'loan' => Loan::class,
            'loan_repayment' => LoanRepayment::class,
            'mgr_slot' => MgrSlot::class,
            'mpesa_transaction' => MpesaTransaction::class,
            'payment_request' => PaymentRequest::class,
        ]);

        $this->defineAbilities();
        $this->scopeRouteBindings();
    }

    /** Role-based abilities. Loan and statement rules live in policies. */
    private function defineAbilities(): void
    {
        $roles = fn (Role ...$allowed) => fn (User $user): bool => $user->member !== null
            && $user->member->active
            && in_array($user->member->role, $allowed, true);

        Gate::define('record-money', $roles(Role::Treasurer));
        Gate::define('manage-members', $roles(Role::Chairperson, Role::Secretary));
        Gate::define('manage-rules', $roles(Role::Chairperson));
        Gate::define('manage-rotation', $roles(Role::Chairperson));
        Gate::define('record-minutes', $roles(Role::Chairperson, Role::Secretary));
        Gate::define('see-books', $roles(Role::Chairperson, Role::Treasurer, Role::Secretary));
    }

    /** A URL can only ever name a record in the signed-in member's own chama. */
    private function scopeRouteBindings(): void
    {
        $scoped = function (string $param, string $class): void {
            Route::bind($param, function (string $value) use ($class): Model {
                /** @var class-string<Model> $class */
                return $class::query()
                    ->where('chama_id', Auth::user()?->member?->chama_id)
                    ->findOrFail($value);
            });
        };

        $scoped('member', Member::class);
        $scoped('loan', Loan::class);
        $scoped('contribution', Contribution::class);
        $scoped('fine', Fine::class);
        $scoped('expense', Expense::class);
        $scoped('meeting', Meeting::class);
        $scoped('slot', MgrSlot::class);
        $scoped('swap', MgrSwapRequest::class);
        $scoped('tx', MpesaTransaction::class);
        $scoped('prompt', PaymentRequest::class);
    }
}
