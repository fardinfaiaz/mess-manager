<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meal_rate_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('billing_period_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->decimal('bazar_total', 10, 2)->default(0);
            $table->unsignedInteger('meal_units')->default(0);
            $table->decimal('rate', 10, 2)->default(0);
            $table->timestamps();

            $table->unique(['billing_period_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meal_rate_records');
    }
};

