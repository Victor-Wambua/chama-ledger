<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mpesa\Gateway\GatewayException;
use App\Mpesa\PaymentRequestService;
use Illuminate\Console\Command;

class ReconcilePayments extends Command
{
    protected $signature = 'chama:reconcile-payments';

    protected $description = 'Ask the payments gateway about M-Pesa prompts still waiting. Posts a contribution only when the gateway says succeeded, and never twice.';

    public function handle(PaymentRequestService $service): int
    {
        if ((string) config('services.mpesa_gateway.url') === '' || (string) config('services.mpesa_gateway.secret_key') === '') {
            $this->line('M-Pesa prompts are not set up (GATEWAY_URL and GATEWAY_SECRET_KEY are empty). Nothing to do.');

            return self::SUCCESS;
        }

        try {
            $outcomes = $service->reconcileWatched();
        } catch (GatewayException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $count = array_count_values(array_map(fn ($o) => $o->kind, $outcomes));
        $this->info(sprintf(
            'Checked %d request(s): %d posted, %d still pending, %d failed, %d need a person.',
            count($outcomes), $count['posted'] ?? 0, $count['pending'] ?? 0, $count['failed'] ?? 0, $count['review'] ?? 0,
        ));

        return self::SUCCESS;
    }
}
