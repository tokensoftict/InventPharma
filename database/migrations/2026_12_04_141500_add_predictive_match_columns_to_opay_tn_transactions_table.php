<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('opay_tn_transactions')) {
            return;
        }

        Schema::table('opay_tn_transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('opay_tn_transactions', 'matched_payment_method_item_id')) {
                $table->unsignedBigInteger('matched_payment_method_item_id')->nullable()->after('invoice_id')->index();
            }
            if (! Schema::hasColumn('opay_tn_transactions', 'matched_payment_id')) {
                $table->unsignedBigInteger('matched_payment_id')->nullable()->after('matched_payment_method_item_id')->index();
            }
            if (! Schema::hasColumn('opay_tn_transactions', 'matched_invoice_type')) {
                $table->string('matched_invoice_type', 191)->nullable()->after('matched_payment_id')->index();
            }
            if (! Schema::hasColumn('opay_tn_transactions', 'matched_invoice_id')) {
                $table->unsignedBigInteger('matched_invoice_id')->nullable()->after('matched_invoice_type')->index();
            }
            if (! Schema::hasColumn('opay_tn_transactions', 'match_confidence')) {
                $table->string('match_confidence', 32)->nullable()->after('matched_invoice_id');
            }
            if (! Schema::hasColumn('opay_tn_transactions', 'match_reason')) {
                $table->string('match_reason', 255)->nullable()->after('match_confidence');
            }
            if (! Schema::hasColumn('opay_tn_transactions', 'matched_at')) {
                $table->timestamp('matched_at')->nullable()->after('match_reason')->index();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('opay_tn_transactions')) {
            return;
        }

        Schema::table('opay_tn_transactions', function (Blueprint $table) {
            foreach ([
                'matched_at',
                'match_reason',
                'match_confidence',
                'matched_invoice_id',
                'matched_invoice_type',
                'matched_payment_id',
                'matched_payment_method_item_id',
            ] as $column) {
                if (Schema::hasColumn('opay_tn_transactions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
