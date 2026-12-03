<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('opay_pos_terminals')) {
            return;
        }

        Schema::create('opay_pos_terminals', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('merchant_id', 64)->index();
            $table->string('sn', 64)->unique();
            $table->string('tn', 32)->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->boolean('status')->default(true)->index();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['merchant_id', 'sn', 'tn'], 'opay_pos_merchant_sn_tn_unique');
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opay_pos_terminals');
    }
};
