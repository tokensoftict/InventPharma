<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private string $indexName = 'invoices_customer_status_date_index';

    /**
     * Supports the customer purchase summary query used by mystore OrderBased coupons:
     * WHERE customer_id = ? AND status_id IN (...) AND invoice_date BETWEEN ? AND ?
     */
    public function up(): void
    {
        if (!Schema::hasTable('invoices') || $this->indexExists()) {
            return;
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->index(['customer_id', 'status_id', 'invoice_date'], $this->indexName);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('invoices') || !$this->indexExists()) {
            return;
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex($this->indexName);
        });
    }

    private function indexExists(): bool
    {
        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            return false;
        }

        return !empty(DB::select('SHOW INDEX FROM invoices WHERE Key_name = ?', [$this->indexName]));
    }
};
