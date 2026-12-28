<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_returns', function (Blueprint $table) {
            $table->foreignUuid('branch_id')
                ->after('supplier_id')
                ->constrained('branches')
                ->restrictOnDelete();

            $table->foreignUuid('approved_by')
                ->nullable()
                ->after('created_by')
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('approved_at')
                ->nullable()
                ->after('approved_by');

            $table->timestamp('posted_at')
                ->nullable()
                ->after('approved_at');
        });

        // Existing nullable GRN relationship ko mandatory banayein.
        Schema::table('purchase_returns', function (Blueprint $table) {
            $table->dropForeign(['goods_receipt_id']);
        });

        Schema::table('purchase_returns', function (Blueprint $table) {
            $table->foreignUuid('goods_receipt_id')
                ->nullable(false)
                ->change();

            $table->foreign('goods_receipt_id')
                ->references('id')
                ->on('goods_receipts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_returns', function (Blueprint $table) {
            $table->dropForeign(['goods_receipt_id']);
            $table->dropForeign(['branch_id']);
            $table->dropForeign(['approved_by']);

            $table->dropColumn([
                'branch_id',
                'approved_by',
                'approved_at',
                'posted_at',
            ]);
        });

        Schema::table('purchase_returns', function (Blueprint $table) {
            $table->foreignUuid('goods_receipt_id')
                ->nullable()
                ->change();

            $table->foreign('goods_receipt_id')
                ->references('id')
                ->on('goods_receipts')
                ->nullOnDelete();
        });
    }
};