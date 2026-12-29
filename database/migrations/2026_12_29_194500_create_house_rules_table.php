<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('house_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mess_id')->constrained()->restrictOnDelete();
            $table->string('title', 120);
            $table->text('description')->nullable();
            $table->decimal('default_fine', 10, 2)->default('0.00');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['mess_id', 'title'], 'house_rules_mess_title_unique');
            $table->index(['mess_id', 'is_active'], 'house_rules_mess_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('house_rules');
    }
};
