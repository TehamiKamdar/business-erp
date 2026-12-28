<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_returns', function (Blueprint $table) {
            $table->foreignUuid('branch_id')
                ->after('customer_id')
                ->constrained('branches')
                ->restrictOnDelete();

            $table->foreignUuid('approved_by')
                ->nullable()
                ->after('created_by')
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->timestamp('posted_at')->nullable()->after('approved_at');

            $table->dropForeign(['sales_invoice_id']);

            $table->foreignUuid('sales_invoice_id')
                ->nullable(false)
                ->change();

            $table->foreign('sales_invoice_id')
                ->references('id')
                ->on('sales_invoices')
                ->restrictOnDelete();
        });

        Schema::table('sales_return_items', function (Blueprint $table) {
            $table->dropForeign(['sales_invoice_item_id']);

            $table->foreignUuid('sales_invoice_item_id')
                ->nullable(false)
                ->change();

            $table->foreign('sales_invoice_item_id')
                ->references('id')
                ->on('sales_invoice_items')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_return_items', function (Blueprint $table) {
            $table->dropForeign(['sales_invoice_item_id']);

            $table->foreignUuid('sales_invoice_item_id')
                ->nullable()
                ->change();

            $table->foreign('sales_invoice_item_id')
                ->references('id')
                ->on('sales_invoice_items')
                ->nullOnDelete();
        });

        Schema::table('sales_returns', function (Blueprint $table) {
            $table->dropForeign(['sales_invoice_id']);

            $table->foreignUuid('sales_invoice_id')
                ->nullable()
                ->change();

            $table->foreign('sales_invoice_id')
                ->references('id')
                ->on('sales_invoices')
                ->nullOnDelete();

            $table->dropConstrainedForeignId('branch_id');
            $table->dropConstrainedForeignId('approved_by');

            $table->dropColumn(['approved_at', 'posted_at']);
        });
    }
};
