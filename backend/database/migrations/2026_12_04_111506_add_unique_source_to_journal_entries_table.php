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
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropIndex('je_source_idx');

            $table->unique(
                ['source_type', 'source_id'],
                'je_source_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropUnique('je_source_unique');

            $table->index(
                ['source_type', 'source_id'],
                'je_source_idx'
            );
        });
    }
};
