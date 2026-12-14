<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('creditpaymentlogs')) {
            return;
        }

        if (! Schema::hasColumn('creditpaymentlogs', 'department')) {
            Schema::table('creditpaymentlogs', function (Blueprint $table) {
                $table->string('department', 120)->nullable()->default('wholesales')->index()->after('payment_date');
            });

            DB::table('creditpaymentlogs')
                ->whereNull('department')
                ->update(['department' => 'wholesales']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('creditpaymentlogs') && Schema::hasColumn('creditpaymentlogs', 'department')) {
            Schema::table('creditpaymentlogs', function (Blueprint $table) {
                $table->dropIndex(['department']);
                $table->dropColumn('department');
            });
        }
    }
};
