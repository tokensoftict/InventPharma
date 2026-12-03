<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('opay_tn_transactions')) {
            return;
        }

        Schema::create('opay_tn_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('mystore_tn_transaction_id')->nullable()->index();
            $table->unsignedBigInteger('pos_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('opay_payment_log_id')->nullable()->index();
            $table->unsignedBigInteger('invoice_id')->nullable()->index();

            $table->string('pay_no', 128)->unique();
            $table->string('order_no', 128)->nullable()->index();
            $table->string('out_order_no', 128)->nullable()->index();
            $table->string('head_merchant_id', 64)->nullable();
            $table->string('merchant_id', 64)->nullable()->index();
            $table->string('sn', 64)->nullable()->index();
            $table->string('tn', 32)->nullable()->index();
            $table->string('status', 32)->default('SUCCESS')->index();

            $table->decimal('amount', 20, 2)->nullable();
            $table->string('currency', 16)->default('NGN');
            $table->string('sender_name', 255)->nullable();
            $table->string('sender_bank', 128)->nullable();
            $table->string('sender_account', 64)->nullable();
            $table->string('recipient_name', 255)->nullable();
            $table->string('receipt_bank', 128)->nullable();
            $table->string('receipt_account', 64)->nullable();
            $table->string('remark', 500)->nullable();
            $table->string('transaction_time', 64)->nullable();
            $table->string('completed_time', 64)->nullable();
            $table->string('rrn', 128)->nullable()->index();
            $table->json('raw_payload')->nullable();

            $table->timestamps();

            if (Schema::hasTable('opay_pos_terminals')) {
                $table->foreign('pos_id')->references('id')->on('opay_pos_terminals')->restrictOnDelete();
            }
            if (Schema::hasTable('users')) {
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            }
            if (Schema::hasTable('opay_payment_logs')) {
                $table->foreign('opay_payment_log_id')->references('id')->on('opay_payment_logs')->nullOnDelete();
            }
            if (Schema::hasTable('invoices')) {
                $table->foreign('invoice_id')->references('id')->on('invoices')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opay_tn_transactions');
    }
};
