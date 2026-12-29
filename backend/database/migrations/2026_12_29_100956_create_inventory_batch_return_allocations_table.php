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
        Schema::create('inventory_batch_return_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('inventory_batch_allocation_id')
                ->constrained(
                    'inventory_batch_allocations',
                    'id',
                    'ibra_allocation_fk'
                )
                ->restrictOnDelete();

            $table->foreignUuid('sales_return_item_id')
                ->constrained(
                    'sales_return_items',
                    'id',
                    'ibra_sales_return_fk'
                )
                ->restrictOnDelete();

            // Returned quantity in base units.
            $table->decimal('returned_quantity', 20, 8);

            // Original FIFO batch cost per base unit.
            $table->decimal('unit_cost', 20, 8);

            $table->timestamps();

            $table->unique(
                ['inventory_batch_allocation_id', 'sales_return_item_id'],
                'batch_return_allocation_unique'
            );

            $table->index(
                'sales_return_item_id',
                'batch_return_sales_item_index'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_batch_return_allocations');
    }
};
