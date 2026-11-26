<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mgr_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained();
            $table->unsignedSmallInteger('position');
            $table->date('payout_month'); // first day of the month the member receives the pot
            $table->string('status')->default('scheduled');
            $table->unsignedBigInteger('paid_cents')->nullable();
            $table->date('paid_on')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries');
            $table->timestamps();

            $table->unique(['chama_id', 'position']);
        });

        Schema::create('mgr_swap_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->foreignId('slot_id')->constrained('mgr_slots');
            $table->foreignId('with_slot_id')->constrained('mgr_slots');
            $table->foreignId('requested_by')->constrained('members');
            $table->string('reason')->nullable();
            $table->string('status')->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('members');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });

        Schema::create('meetings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->date('held_on');
            $table->string('title');
            $table->string('venue')->nullable();
            $table->text('minutes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('members');
            $table->timestamps();
        });

        Schema::create('meeting_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained();
            $table->string('status');

            $table->unique(['meeting_id', 'member_id']);
        });

        Schema::create('resolutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->text('text');
            $table->string('outcome');
        });

        Schema::create('mpesa_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->string('filename');
            $table->string('sha256', 64);
            $table->unsignedInteger('rows_total')->default(0);
            $table->unsignedInteger('rows_new')->default(0);
            $table->unsignedInteger('rows_duplicate')->default(0);
            $table->unsignedInteger('rows_invalid')->default(0);
            $table->unsignedInteger('rows_matched')->default(0);
            $table->json('errors')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('mpesa_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_id')->constrained('mpesa_imports')->cascadeOnDelete();
            $table->string('receipt');
            $table->dateTime('paid_at');
            $table->unsignedBigInteger('amount_cents');
            $table->string('phone')->nullable();
            $table->string('account_ref')->nullable();
            $table->string('payer_name')->nullable();
            $table->string('status');
            $table->string('match_method')->nullable(); // phone | account_ref | manual
            $table->foreignId('member_id')->nullable()->constrained('members');
            $table->string('note')->nullable();
            $table->foreignId('receipt_entry_id')->constrained('journal_entries');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Re-uploading a statement can never double-count a payment.
            $table->unique(['chama_id', 'receipt']);
            $table->index(['chama_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mpesa_transactions');
        Schema::dropIfExists('mpesa_imports');
        Schema::dropIfExists('resolutions');
        Schema::dropIfExists('meeting_attendances');
        Schema::dropIfExists('meetings');
        Schema::dropIfExists('mgr_swap_requests');
        Schema::dropIfExists('mgr_slots');
    }
};
