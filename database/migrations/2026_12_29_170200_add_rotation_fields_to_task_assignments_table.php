<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_assignments', function (Blueprint $table) {
            $table->foreignId('duty_rotation_id')
                ->nullable()
                ->after('mess_id')
                ->constrained('duty_rotations')
                ->nullOnDelete();
            $table->date('rotation_cycle_date')->nullable()->after('due_date');

            $table->unique(['duty_rotation_id', 'rotation_cycle_date'], 'task_assignments_rotation_cycle_unique');
        });
    }

    public function down(): void
    {
        Schema::table('task_assignments', function (Blueprint $table) {
            $table->dropUnique('task_assignments_rotation_cycle_unique');
            $table->dropConstrainedForeignId('duty_rotation_id');
            $table->dropColumn('rotation_cycle_date');
        });
    }
};
