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
        Schema::create('inventory_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('warehouse_id')
                ->constrained('warehouses')
                ->restrictOnDelete();

            $table->foreignUuid('product_id')
                ->constrained('products')
                ->restrictOnDelete();

            $table->foreignUuid('goods_receipt_item_id')
                ->constrained('goods_receipt_items')
                ->restrictOnDelete();

            $table->decimal('received_quantity', 20, 8);
            $table->decimal('remaining_quantity', 20, 8);

            // Cost per base unit
            $table->decimal('unit_cost', 15, 4);

            $table->timestamp('received_at');

            $table->timestamps();

            $table->index(
                ['warehouse_id', 'product_id', 'received_at'],
                'inventory_batches_fifo_index'
            );

            $table->unique(
                'goods_receipt_item_id',
                'inventory_batches_grn_item_unique'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_batches');
    }
};
