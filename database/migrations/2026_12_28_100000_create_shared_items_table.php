<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mess_id')->constrained();
            $table->string('name', 100);
            $table->enum('condition', ['good', 'worn', 'damaged'])->default('good');
            $table->boolean('is_available')->default(true);
            $table->timestamps();

            // Item names are unique inside one mess
            $table->unique(['mess_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_items');
    }
};
