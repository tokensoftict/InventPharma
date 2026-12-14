<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        if (! Schema::hasColumn('users', 'is_cashier')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_cashier')->default(false)->index()->after('status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'is_cashier')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex(['is_cashier']);
                $table->dropColumn('is_cashier');
            });
        }
    }
};
