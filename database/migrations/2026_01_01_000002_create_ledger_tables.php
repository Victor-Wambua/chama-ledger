<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->string('code', 8);
            $table->string('name');
            $table->string('type');
            $table->timestamps();

            $table->unique(['chama_id', 'code']);
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chama_id')->constrained()->cascadeOnDelete();
            $table->date('entry_date')->index();
            $table->string('description');
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('reverses_entry_id')->nullable()->unique()->constrained('journal_entries');
            $table->unsignedSmallInteger('line_count');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['source_type', 'source_id']);
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained('journal_entries');
            $table->foreignId('account_id')->constrained('accounts');
            // Optional sub-ledger dimension: whose savings / loan / fine this line is.
            $table->foreignId('member_id')->nullable()->constrained('members');
            $table->unsignedBigInteger('debit_cents')->default(0);
            $table->unsignedBigInteger('credit_cents')->default(0);
            $table->string('memo')->nullable();

            $table->index(['account_id', 'member_id']);
        });

        $this->installGuards();
    }

    /**
     * The ledger is append-only and always balanced, enforced by the database
     * itself, so no application bug (or console session) can break the books.
     */
    private function installGuards(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('The ledger guard triggers are written for SQLite.');
        }

        $immutable = [
            ['journal_entries', 'UPDATE'], ['journal_entries', 'DELETE'],
            ['journal_lines', 'UPDATE'], ['journal_lines', 'DELETE'],
        ];
        foreach ($immutable as [$table, $verb]) {
            $name = "{$table}_no_".strtolower($verb);
            DB::unprepared(<<<SQL
                CREATE TRIGGER {$name} BEFORE {$verb} ON {$table}
                BEGIN
                    SELECT RAISE(ABORT, 'The ledger is immutable: post a reversing entry instead.');
                END
                SQL);
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER journal_lines_shape BEFORE INSERT ON journal_lines
            BEGIN
                SELECT RAISE(ABORT, 'A journal line must have exactly one positive side.')
                WHERE NOT ((NEW.debit_cents > 0 AND NEW.credit_cents = 0)
                        OR (NEW.credit_cents > 0 AND NEW.debit_cents = 0));

                SELECT RAISE(ABORT, 'A journal entry cannot take more lines than it declared.')
                WHERE (SELECT COUNT(*) FROM journal_lines WHERE journal_entry_id = NEW.journal_entry_id)
                    >= (SELECT line_count FROM journal_entries WHERE id = NEW.journal_entry_id);

                SELECT RAISE(ABORT, 'Account and journal entry belong to different chamas.')
                WHERE (SELECT chama_id FROM accounts WHERE id = NEW.account_id)
                   != (SELECT chama_id FROM journal_entries WHERE id = NEW.journal_entry_id);
            END
            SQL);

        // When the last declared line lands, debits must equal credits.
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER journal_lines_balanced AFTER INSERT ON journal_lines
            BEGIN
                SELECT RAISE(ABORT, 'Journal entry does not balance: debits must equal credits.')
                WHERE (SELECT COUNT(*) FROM journal_lines WHERE journal_entry_id = NEW.journal_entry_id)
                    = (SELECT line_count FROM journal_entries WHERE id = NEW.journal_entry_id)
                  AND (SELECT SUM(debit_cents) FROM journal_lines WHERE journal_entry_id = NEW.journal_entry_id)
                   != (SELECT SUM(credit_cents) FROM journal_lines WHERE journal_entry_id = NEW.journal_entry_id);
            END
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('accounts');
    }
};
