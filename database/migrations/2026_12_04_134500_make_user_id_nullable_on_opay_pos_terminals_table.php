<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('opay_pos_terminals')) {
            return;
        }

        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            $fkExists = DB::select(
                "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'opay_pos_terminals'
                   AND CONSTRAINT_NAME = 'opay_pos_terminals_user_id_foreign'
                   AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
            );

            if (! empty($fkExists)) {
                Schema::table('opay_pos_terminals', function (Blueprint $table) {
                    $table->dropForeign('opay_pos_terminals_user_id_foreign');
                });
            }
        }

        Schema::table('opay_pos_terminals', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });

        if ($driver === 'mysql') {
            Schema::table('opay_pos_terminals', function (Blueprint $table) {
                $table->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('opay_pos_terminals')) {
            return;
        }

        $driver = DB::getDriverName();

        if (DB::table('opay_pos_terminals')->whereNull('user_id')->doesntExist()) {
            if ($driver === 'mysql') {
                Schema::table('opay_pos_terminals', function (Blueprint $table) {
                    $table->dropForeign(['user_id']);
                });
            }

            Schema::table('opay_pos_terminals', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->nullable(false)->change();
            });

            if ($driver === 'mysql') {
                Schema::table('opay_pos_terminals', function (Blueprint $table) {
                    $table->foreign('user_id')
                        ->references('id')
                        ->on('users')
                        ->restrictOnDelete();
                });
            }
        }
    }
};
