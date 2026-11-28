<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members');
            $table->unsignedBigInteger('amount_cents');
            $table->string('period', 7)->nullable(); // null: oldest unpaid month first
            // The id the gateway sees as the payment's reference: CONTRIB-<this row's id>.
            $table->string('reference', 64)->nullable()->unique();
            $table->string('idempotency_key', 64)->unique();
            $table->string('phone_masked')->nullable();
            $table->string('status')->default('pending');
            $table->string('note')->nullable();
            // What the gateway last said.
            $table->string('gateway_payment_id', 64)->nullable()->unique();
            $table->string('gateway_status', 20)->nullable();
            $table->json('gateway_flags')->nullable();
            $table->string('gateway_receipt', 40)->nullable();
            $table->string('result_desc')->nullable();
            $table->string('review_reason', 40)->nullable();
            // What it became in the books.
            $table->foreignId('mpesa_transaction_id')->nullable()->constrained('mpesa_transactions');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries');
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['chama_id', 'status']);
        });

        // A prompt that the gateway confirms is recorded like a statement line, but no CSV was involved.
        Schema::table('mpesa_transactions', function (Blueprint $table) {
            $table->foreignId('import_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_requests');
    }
};
