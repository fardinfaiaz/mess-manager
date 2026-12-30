<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_allocation_id')->constrained('expense_allocations')->restrictOnDelete();
            $table->foreignId('expense_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('membership_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            $table->boolean('posted')->default(false);
            $table->timestamps();

            $table->unique(['expense_allocation_id', 'membership_id'], 'expense_shares_allocation_member_unique');
            $table->index(['membership_id', 'billing_period_id', 'posted'], 'expense_shares_member_period_posted_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_shares');
    }
};
