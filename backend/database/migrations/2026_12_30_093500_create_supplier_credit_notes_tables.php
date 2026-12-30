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
        Schema::create('supplier_credit_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('supplier_id')
                ->constrained('suppliers')
                ->restrictOnDelete();

            $table->foreignUuid('supplier_invoice_id')
                ->constrained('supplier_invoices')
                ->restrictOnDelete();

            $table->foreignUuid('purchase_return_id')
                ->constrained('purchase_returns')
                ->restrictOnDelete();

            $table->foreignUuid('branch_id')
                ->constrained('branches')
                ->restrictOnDelete();

            $table->string('credit_note_number');
            $table->date('credit_note_date');

            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('total_amount', 15, 2)->default(0);

            $table->decimal('applied_amount', 15, 2)->default(0);
            $table->decimal('refunded_amount', 15, 2)->default(0);
            $table->decimal('remaining_amount', 15, 2)->default(0);

            $table->string('status')->default('posted');
            // posted, partially_applied, applied, partially_refunded, refunded

            $table->text('notes')->nullable();

            $table->foreignUuid('journal_entry_id')
                ->nullable()
                ->constrained('journal_entries')
                ->restrictOnDelete();

            $table->foreignUuid('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignUuid('posted_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('posted_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['branch_id', 'credit_note_number'],
                'supplier_credit_note_number_unique'
            );

            $table->unique(
                ['purchase_return_id', 'supplier_invoice_id'],
                'supplier_credit_note_return_invoice_unique'
            );

            $table->index(['supplier_id', 'status']);
            $table->index(['supplier_invoice_id', 'status']);
        });

        Schema::create('supplier_credit_note_items', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('supplier_credit_note_id')
                ->constrained('supplier_credit_notes')
                ->cascadeOnDelete();

            $table->foreignUuid('purchase_return_item_id')
                ->constrained('purchase_return_items')
                ->restrictOnDelete();

            $table->foreignUuid('supplier_invoice_item_id')
                ->constrained('supplier_invoice_items')
                ->restrictOnDelete();

            $table->decimal('quantity', 20, 8);
            $table->decimal('unit_cost', 15, 2);

            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('total_amount', 15, 2)->default(0);

            $table->timestamps();

            $table->unique(
                ['purchase_return_item_id', 'supplier_invoice_item_id'],
                'supplier_credit_note_return_invoice_item_unique'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_credit_notes_items');
        Schema::dropIfExists('supplier_credit_notes');
    }
};
