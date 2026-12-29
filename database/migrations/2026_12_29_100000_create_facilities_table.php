<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('facilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mess_id')->constrained();
            $table->string('name', 100);
            $table->time('open_time');
            $table->time('close_time');
            $table->unsignedSmallInteger('slot_minutes');
            $table->unsignedTinyInteger('max_per_day');   // slots one member may book per day
            $table->boolean('is_open')->default(true);
            $table->timestamps();

            // Facility names are unique inside one mess
            $table->unique(['mess_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('facilities');
    }
};
