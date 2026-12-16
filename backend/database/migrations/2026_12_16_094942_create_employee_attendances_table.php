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
        Schema::create('employee_attendance', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('company_id')
                ->constrained('companies')
                ->restrictOnDelete();

            $table->foreignUuid('branch_id')
                ->constrained('branches')
                ->restrictOnDelete();

            $table->foreignUuid('employee_id')
                ->constrained('employees')
                ->restrictOnDelete();

            $table->date('attendance_date');

            $table->timestamp('check_in_at')->nullable();
            $table->timestamp('check_out_at')->nullable();

            $table->string('status', 30)->default('present');
            // present, absent, late, half_day, on_leave

            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('early_leaving_minutes')->default(0);
            $table->unsignedInteger('worked_minutes')->default(0);

            $table->string('source', 30)->default('manual');
            // manual, device, system

            $table->text('notes')->nullable();

            $table->foreignUuid('recorded_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->unique(
                ['employee_id', 'attendance_date'],
                'emp_attendance_employee_date_unique'
            );

            $table->index(
                ['company_id', 'branch_id', 'attendance_date'],
                'emp_attendance_branch_date_idx'
            );

            $table->index(
                ['company_id', 'status', 'attendance_date'],
                'emp_attendance_status_date_idx'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_attendances');
    }
};
