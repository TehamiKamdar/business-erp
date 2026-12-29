<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('customer_id')
                ->constrained('customers')
                ->restrictOnDelete();

            $table->foreignUuid('sales_credit_note_id')
                ->constrained('sales_credit_notes')
                ->restrictOnDelete();

            $table->foreignUuid('cash_bank_account_id')
                ->constrained('cash_bank_accounts')
                ->restrictOnDelete();

            $table->foreignUuid('branch_id')
                ->constrained('branches')
                ->restrictOnDelete();

            $table->string('refund_number');
            $table->date('refund_date');

            $table->decimal('amount', 20, 2);

            $table->string('status')->default('draft');

            $table->string('reference_number')->nullable();
            $table->text('notes')->nullable();

            $table->foreignUuid('created_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->foreignUuid('posted_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('posted_at')->nullable();

            $table->timestamps();

            $table->unique(
                ['branch_id', 'refund_number'],
                'customer_refunds_branch_number_unique'
            );

            $table->index(['branch_id', 'refund_date']);
            $table->index(['sales_credit_note_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_refunds');
    }
};
