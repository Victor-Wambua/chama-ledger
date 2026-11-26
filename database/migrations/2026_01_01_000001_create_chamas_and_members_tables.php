<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chamas', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('currency', 3)->default('KES');
            // Contribution rules. Money is integer cents; rates are basis points.
            $table->unsignedBigInteger('contribution_cents');
            $table->unsignedBigInteger('mgr_contribution_cents')->default(0);
            $table->unsignedTinyInteger('contribution_due_day')->default(10);
            $table->unsignedTinyInteger('fine_grace_days')->default(5);
            $table->unsignedBigInteger('late_fine_cents')->default(0);
            // Loan rules. Interest is per month.
            $table->unsignedSmallInteger('loan_interest_bps');
            $table->string('loan_method');
            $table->unsignedTinyInteger('loan_limit_multiple')->default(3);
            $table->unsignedTinyInteger('loan_max_term_months')->default(12);
            $table->unsignedSmallInteger('loan_penalty_bps')->default(500);
            $table->unsignedSmallInteger('loan_default_after_days')->default(90);
            $table->unsignedTinyInteger('approvals_required')->default(2);
            $table->unsignedTinyInteger('cycle_length_months')->default(12);
            $table->date('cycle_started_on');
            $table->timestamps();
        });

        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->unsignedInteger('member_no');
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('role')->default('member');
            $table->date('joined_on');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['chama_id', 'member_no']);
            $table->index('phone');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('members');
        Schema::dropIfExists('chamas');
    }
};
