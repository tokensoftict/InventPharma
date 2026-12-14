<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('daily_reconciliations')) {
            Schema::create('daily_reconciliations', function (Blueprint $table) {
                $table->id();
                $table->date('reconciliation_date')->index();
                $table->string('department', 32)->default('all')->index();
                $table->unsignedBigInteger('cashier_id')->nullable()->index();
                $table->unsignedBigInteger('scope_cashier_key')->default(0);
                $table->string('status', 32)->default('draft')->index();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('reconciled_by')->nullable()->index();
                $table->timestamp('reconciled_at')->nullable();
                $table->timestamps();

                $table->unique(
                    ['reconciliation_date', 'department', 'scope_cashier_key'],
                    'daily_reconciliations_scope_unique'
                );

                if (Schema::hasTable('users')) {
                    $table->foreign('cashier_id')->references('id')->on('users')->nullOnDelete();
                    $table->foreign('reconciled_by')->references('id')->on('users')->nullOnDelete();
                }
            });
        }

        if (! Schema::hasTable('daily_reconciliation_items')) {
            Schema::create('daily_reconciliation_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('daily_reconciliation_id')->index();
                $table->string('account_type', 32)->index(); // cash_drawer, pos_terminal, cheque, bank_account
                $table->string('account_key', 100);
                $table->string('account_label', 255);
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->unsignedBigInteger('pos_terminal_id')->nullable()->index();
                $table->unsignedBigInteger('bank_account_id')->nullable()->index();
                $table->decimal('expected_amount', 20, 2)->default(0);
                $table->decimal('actual_amount', 20, 2)->nullable();
                $table->decimal('difference', 20, 2)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique(
                    ['daily_reconciliation_id', 'account_key'],
                    'daily_reconciliation_items_key_unique'
                );

                $table->foreign('daily_reconciliation_id')
                    ->references('id')
                    ->on('daily_reconciliations')
                    ->cascadeOnDelete();

                if (Schema::hasTable('users')) {
                    $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
                }
                if (Schema::hasTable('opay_pos_terminals')) {
                    $table->foreign('pos_terminal_id')->references('id')->on('opay_pos_terminals')->nullOnDelete();
                }
                if (Schema::hasTable('bank_accounts')) {
                    $table->foreign('bank_account_id')->references('id')->on('bank_accounts')->nullOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_reconciliation_items');
        Schema::dropIfExists('daily_reconciliations');
    }
};
