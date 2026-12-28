<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repair_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mess_id')->constrained();
            $table->foreignId('membership_id')->constrained();                 // who reported it
            $table->foreignId('room_id')->nullable()->constrained();           // null = shared area
            $table->enum('category', ['electrical', 'plumbing', 'furniture', 'other']);
            $table->enum('priority', ['normal', 'urgent'])->default('normal');
            $table->text('description');
            $table->enum('status', ['submitted', 'in_progress', 'resolved', 'rejected'])->default('submitted');
            $table->string('assignee', 100)->nullable();                       // e.g. "Karim, electrician"
            $table->decimal('cost', 10, 2)->nullable();
            $table->foreignId('expense_id')->nullable()->constrained();        // F2 expense made from the cost
            $table->timestamps();

            $table->index(['mess_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repair_tickets');
    }
};
