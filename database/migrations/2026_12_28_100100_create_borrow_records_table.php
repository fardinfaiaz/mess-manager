<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('borrow_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shared_item_id')->constrained();
            $table->foreignId('membership_id')->constrained();
            $table->dateTime('borrowed_at');
            $table->date('due_date');
            $table->dateTime('returned_at')->nullable();   // null = still borrowed
            $table->enum('return_condition', ['good', 'worn', 'damaged'])->nullable();
            $table->timestamps();

            $table->index(['shared_item_id', 'returned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('borrow_records');
    }
};
