<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stores full JSON snapshots of report responses (currently the
     * designation-hierarchy report) so historical point-in-time views
     * survive org changes.
     */
    public function up(): void
    {
        Schema::create('report_snapshots', function (Blueprint $table) {
            $table->id();

            $table->string('report_type')->default('designation_hierarchy');
            $table->string('title')->nullable();

            // filters_applied used for the run (text: exact json_encode round-trip,
            // MySQL's json type reorders object keys)
            $table->text('filters');

            // Full report response: {data: [...tree...], meta: {...}}
            // longText: a full-org snapshot payload can exceed64KB (text limit)
            $table->longText('payload');

            // Lean list-view summary (root employee + headcounts)
            $table->text('summary')->nullable();

            $table->foreignId('root_employee_id')
                  ->nullable()
                  ->constrained('employees')
                  ->nullOnDelete();

            $table->date('as_of_date')->nullable();

            $table->foreignId('created_by')
                  ->constrained('users')
                  ->cascadeOnDelete();

            $table->timestamps();

            $table->index('report_type');
            $table->index('root_employee_id');
            $table->index('as_of_date');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_snapshots');
    }
};
