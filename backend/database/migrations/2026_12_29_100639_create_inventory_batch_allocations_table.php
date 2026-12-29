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
        Schema::create('inventory_batch_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('inventory_batch_id')
                ->constrained('inventory_batches')
                ->restrictOnDelete();

            $table->foreignUuid('delivery_item_id')
                ->constrained('delivery_items')
                ->restrictOnDelete();

            // Quantities are always in base units.
            $table->decimal('allocated_quantity', 20, 8);

            // Quantity restored through sales returns.
            $table->decimal('returned_quantity', 20, 8)->default(0);

            // Cost per base unit at the time of dispatch.
            $table->decimal('unit_cost', 20, 8);

            $table->timestamps();

            $table->unique(
                ['inventory_batch_id', 'delivery_item_id'],
                'inventory_batch_delivery_unique'
            );

            $table->index(
                'delivery_item_id',
                'inventory_batch_allocations_delivery_index'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_batch_allocations');
    }
};
