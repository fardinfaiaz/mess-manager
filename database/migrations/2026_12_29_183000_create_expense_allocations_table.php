<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mess_id')->constrained()->restrictOnDelete();
            $table->foreignId('expense_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by_membership_id')->constrained('memberships')->restrictOnDelete();
            $table->string('scope', 30);
            $table->string('method', 30);
            $table->boolean('include_manager')->default(false);
            $table->decimal('total_amount', 10, 2);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique('expense_id', 'expense_allocations_expense_unique');
            $table->index(['mess_id', 'billing_period_id'], 'expense_allocations_mess_period_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_allocations');
    }
};
