<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('move_out_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mess_id')->constrained();
            $table->foreignId('membership_id')->constrained();
            $table->date('planned_date');
            $table->string('reason', 500)->nullable();
            $table->enum('status', ['requested', 'settled', 'completed', 'cancelled'])->default('requested');

            // The settlement summary. final_amount above zero is a refund, below zero is still owed.
            $table->decimal('deposit', 10, 2)->nullable();
            $table->decimal('reimbursement', 10, 2)->nullable();
            $table->decimal('dues', 10, 2)->nullable();
            $table->decimal('final_amount', 10, 2)->nullable();
            $table->string('settlement_note', 500)->nullable();
            $table->foreignId('settled_by')->nullable()->constrained('users');
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['mess_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('move_out_requests');
    }
};
