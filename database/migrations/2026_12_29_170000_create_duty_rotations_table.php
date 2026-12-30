<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duty_rotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mess_id')->constrained();
            $table->foreignId('room_id')->nullable()->constrained();
            $table->foreignId('task_type_id')->constrained('task_types');
            $table->foreignId('created_by_membership_id')->constrained('memberships');
            $table->string('frequency', 20);
            $table->date('start_date');
            $table->date('next_due_date');
            $table->unsignedInteger('current_index')->default(0);
            $table->unsignedInteger('cycles_generated')->default(0);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['mess_id', 'is_active']);
            $table->index(['mess_id', 'room_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duty_rotations');
    }
};
