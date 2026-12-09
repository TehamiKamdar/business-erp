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
        Schema::table('supplier_invoice_items', function (Blueprint $table) {
            $table->foreignUuid('goods_receipt_item_id')
                ->nullable()
                ->after('supplier_invoice_id')
                ->constrained('goods_receipt_items')
                ->restrictOnDelete();

            $table->index('goods_receipt_item_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('supplier_invoice_items', function (Blueprint $table) {
            $table->dropForeign(['goods_receipt_item_id']);
            $table->dropIndex(['goods_receipt_item_id']);
            $table->dropColumn('goods_receipt_item_id');
        });
    }
};
