<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opening_stocks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('warehouse_id')->constrained()->restrictOnDelete();
            $table->date('opening_date');
            $table->decimal('total_value', 20, 2)->default(0);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('opening_stock_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('opening_stock_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('unit_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 20, 8);
            $table->decimal('conversion_factor', 20, 8);
            $table->decimal('base_quantity', 20, 8);
            $table->decimal('unit_cost', 20, 8); // selected unit ki cost
            $table->timestamps();
        });

        // opening stock ki batch ka koi GRN item nahi hota
        Schema::table('inventory_batches', function (Blueprint $table) {
            $table->uuid('goods_receipt_item_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_stock_items');
        Schema::dropIfExists('opening_stocks');
    }
};
