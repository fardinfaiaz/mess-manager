<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('membership_id')->constrained();
            $table->foreignId('issued_by')->constrained('users');
            $table->string('reason', 500);
            $table->date('date');
            $table->boolean('counted_in_strike')->default(true);
            $table->timestamps();

            $table->index(['membership_id', 'counted_in_strike']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warnings');
    }
};
