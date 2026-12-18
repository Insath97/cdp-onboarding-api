<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('giam_user_id')->nullable()->unique()->after('id');
            $table->string('employee_code', 50)->nullable()->index()->after('giam_user_id');
            $table->string('identity_source', 20)->default('local')->index()->after('employee_code');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['giam_user_id', 'employee_code', 'identity_source']);
        });
    }
};
