<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Stores effective-dated designation assignments for employees (promotion/transfer history).
     * Only ONE active record (effective_to IS NULL) per employee at any given time.
     */
    public function up(): void
    {
        Schema::create('employee_designation_histories', function (Blueprint $table) {
            $table->id();

            // The employee whose designation history is tracked
            $table->foreignId('employee_id')
                  ->constrained('employees')
                  ->cascadeOnDelete();

            // The designation held during this period
            $table->foreignId('designation_id')
                  ->constrained('designations')
                  ->cascadeOnDelete();

            // Department snapshot during this period (designation's department)
            $table->foreignId('department_id')
                  ->nullable()
                  ->constrained('departments')
                  ->nullOnDelete();

            $table->enum('change_type', [
                'promotion',
                'transfer',
                'demotion',
                'appointment',
                'correction',
            ])->default('appointment');

            $table->date('effective_from');
            $table->date('effective_to')->nullable(); // NULL = currently active

            $table->string('reason', 500)->nullable();
            $table->string('remarks', 500)->nullable();

            // Admin/user who recorded the designation change
            $table->foreignId('changed_by')
                  ->constrained('users')
                  ->cascadeOnDelete();

            $table->timestamps();

            $table->index(
                ['employee_id', 'effective_from', 'effective_to'],
                'idx_emp_designation_lookup'
            );

            $table->index(['designation_id'], 'idx_emp_designation_desig');
            $table->index(['change_type'], 'idx_emp_designation_change_type');
        });

        $this->backfillCurrentRecords();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_designation_histories');
    }

    /**
     * Seed one "current" history record per employee that has a designation,
     * so the history/report works immediately for existing data.
     */
    private function backfillCurrentRecords(): void
    {
        $defaultUserId = DB::table('users')->orderBy('id')->value('id');

        if (! $defaultUserId) {
            return; // No users yet (e.g. fresh install) - nothing to backfill against
        }

        $employees = DB::table('employees')
            ->whereNotNull('designation_id')
            ->get(['id', 'designation_id', 'department_id', 'start_date', 'joined_at', 'created_at']);

        foreach ($employees as $employee) {
            $effectiveFrom = $employee->start_date
                ?? $employee->joined_at
                ?? ($employee->created_at ? date('Y-m-d', strtotime($employee->created_at)) : now()->format('Y-m-d'));

            DB::table('employee_designation_histories')->insert([
                'employee_id'    => $employee->id,
                'designation_id' => $employee->designation_id,
                'department_id'  => $employee->department_id,
                'change_type'    => 'appointment',
                'effective_from' => $effectiveFrom,
                'effective_to'   => null,
                'reason'         => 'Initial designation record',
                'changed_by'     => $defaultUserId,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }
    }
};
