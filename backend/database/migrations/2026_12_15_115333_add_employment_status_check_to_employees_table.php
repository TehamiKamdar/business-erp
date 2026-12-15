<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            ALTER TABLE employees
            ADD CONSTRAINT employees_employment_status_check
            CHECK (
                employment_status IN (
                    'active',
                    'inactive',
                    'on_leave',
                    'suspended',
                    'resigned',
                    'terminated'
                )
            )
        ");
    }

    public function down(): void
    {
        DB::statement("
            ALTER TABLE employees
            DROP CHECK employees_employment_status_check
        ");
    }
};