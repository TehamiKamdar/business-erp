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
        Schema::table('sales_credit_notes', function (Blueprint $table) {
            $table->decimal('applied_amount', 20, 2)->default(0)->after('total_amount');
            $table->decimal('refunded_amount', 20, 2)->default(0)->after('applied_amount');
            $table->decimal('remaining_amount', 20, 2)->default(0)->after('refunded_amount');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sales_credit_notes', function (Blueprint $table) {
            $table->dropColumn('remaining_amount');
            $table->dropColumn('refunded_amount');
            $table->dropColumn('applied_amount');
        });
    }
};
