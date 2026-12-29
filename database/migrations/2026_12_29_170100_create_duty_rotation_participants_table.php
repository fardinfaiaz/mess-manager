<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duty_rotation_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('duty_rotation_id')->constrained('duty_rotations')->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained('memberships');
            $table->unsignedInteger('position');
            $table->timestamps();

            $table->unique(['duty_rotation_id', 'membership_id'], 'dr_participants_rotation_member_unique');
            $table->unique(['duty_rotation_id', 'position'], 'dr_participants_rotation_position_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duty_rotation_participants');
    }
};
