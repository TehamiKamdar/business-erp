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
        Schema::create('sales_credit_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('sales_return_id')
                ->unique()
                ->constrained('sales_returns')
                ->restrictOnDelete();

            $table->foreignUuid('sales_invoice_id')
                ->constrained('sales_invoices')
                ->restrictOnDelete();

            $table->foreignUuid('customer_id')
                ->constrained('customers')
                ->restrictOnDelete();

            $table->foreignUuid('branch_id')
                ->constrained('branches')
                ->restrictOnDelete();

            $table->string('credit_note_number');
            $table->date('credit_note_date');

            $table->string('status')->default('draft');
            // draft, posted, cancelled

            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('total_amount', 15, 2)->default(0);

            $table->text('notes')->nullable();

            $table->foreignUuid('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('posted_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['branch_id', 'credit_note_number'],
                'sales_credit_notes_branch_number_unique'
            );

            $table->index(['branch_id', 'credit_note_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sales_credit_notes');
    }
};
