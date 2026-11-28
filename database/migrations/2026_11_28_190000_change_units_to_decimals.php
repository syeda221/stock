<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('stock_in_items', function (Blueprint $table) {
            $table->decimal('units_received', 14, 3)->change();
        });

        Schema::table('stock_out_items', function (Blueprint $table) {
            $table->decimal('units_dispatch', 14, 3)->change();
        });

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->decimal('units', 14, 3)->default(0)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->integer('units')->default(0)->change();
        });

        Schema::table('stock_out_items', function (Blueprint $table) {
            $table->integer('units_dispatch')->change();
        });

        Schema::table('stock_in_items', function (Blueprint $table) {
            $table->integer('units_received')->change();
        });
    }
};
