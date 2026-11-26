<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained();
            $table->unsignedBigInteger('principal_cents');
            // The rules in force when the loan was applied for: later rule changes do not touch it.
            $table->string('method');
            $table->unsignedSmallInteger('interest_bps');
            $table->unsignedTinyInteger('term_months');
            $table->string('purpose')->nullable();
            $table->string('status')->default('applied');
            $table->date('applied_on');
            $table->date('disbursed_on')->nullable();
            $table->foreignId('disbursed_by')->nullable()->constrained('members');
            $table->foreignId('disbursement_entry_id')->nullable()->constrained('journal_entries');
            $table->date('settled_on')->nullable();
            $table->date('defaulted_on')->nullable();
            $table->timestamps();

            $table->index(['chama_id', 'status']);
        });

        Schema::create('loan_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained();
            $table->string('decision'); // approve | reject
            $table->string('comment')->nullable();
            $table->timestamps();

            $table->unique(['loan_id', 'member_id']);
        });

        Schema::create('loan_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('number');
            $table->date('due_on');
            $table->unsignedBigInteger('principal_cents');
            $table->unsignedBigInteger('interest_cents');
            $table->unsignedBigInteger('penalty_cents')->default(0);
            $table->unsignedBigInteger('principal_paid_cents')->default(0);
            $table->unsignedBigInteger('interest_paid_cents')->default(0);
            $table->unsignedBigInteger('penalty_paid_cents')->default(0);
            $table->date('penalty_applied_on')->nullable();
            $table->timestamps();

            $table->unique(['loan_id', 'number']);
            $table->index('due_on');
        });

        Schema::create('loan_repayments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedBigInteger('penalty_cents');
            $table->unsignedBigInteger('interest_cents');
            $table->unsignedBigInteger('principal_cents');
            $table->date('paid_on');
            $table->string('method')->default('mpesa');
            $table->string('reference')->nullable();
            $table->boolean('is_settlement')->default(false);
            $table->foreignId('journal_entry_id')->constrained('journal_entries');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_repayments');
        Schema::dropIfExists('loan_installments');
        Schema::dropIfExists('loan_approvals');
        Schema::dropIfExists('loans');
    }
};
