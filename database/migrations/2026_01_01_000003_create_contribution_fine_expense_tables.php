<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained();
            $table->string('kind');
            $table->string('period', 7); // 2026-03: the month this payment counts towards
            $table->unsignedBigInteger('amount_cents');
            $table->date('paid_on');
            $table->string('method')->default('cash');
            $table->string('reference')->nullable();
            $table->foreignId('journal_entry_id')->constrained('journal_entries');
            $table->unsignedBigInteger('mpesa_transaction_id')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('void_entry_id')->nullable()->constrained('journal_entries');
            $table->timestamps();

            $table->index(['chama_id', 'kind', 'period']);
            $table->index(['member_id', 'kind', 'period']);
        });

        Schema::create('fines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained();
            $table->string('kind');
            $table->string('period', 7)->nullable();
            $table->string('reason');
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedBigInteger('paid_cents')->default(0);
            $table->string('status')->default('unpaid');
            $table->date('imposed_on');
            $table->foreignId('imposed_entry_id')->constrained('journal_entries');
            $table->timestamp('waived_at')->nullable();
            $table->timestamps();

            // The late-fine command can run any number of times: one fine per member per month.
            $table->unique(['member_id', 'kind', 'period']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->date('incurred_on');
            $table->string('category');
            $table->string('description');
            $table->unsignedBigInteger('amount_cents');
            $table->string('reference')->nullable();
            $table->foreignId('journal_entry_id')->constrained('journal_entries');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('void_entry_id')->nullable()->constrained('journal_entries');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('fines');
        Schema::dropIfExists('contributions');
    }
};
