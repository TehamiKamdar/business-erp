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
        Schema::create('modules', function (Blueprint $table) {
            $table->string('code')->primary();
            $table->string('name');
            $table->string('depends_on')->nullable();
            $table->timestamps();

            $table->foreign('depends_on')->references('code')->on('modules');
        });

        Schema::create('company_modules', function (Blueprint $table) {
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('module_code');
            $table->timestamp('expires_at')->nullable(); // null = koi expiry nahi
            $table->timestamps();

            $table->foreign('module_code')->references('code')->on('modules');
            $table->primary(['company_id', 'module_code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_modules');
        Schema::dropIfExists('modules');
    }
};
