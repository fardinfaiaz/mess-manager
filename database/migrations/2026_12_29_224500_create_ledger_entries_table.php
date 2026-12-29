<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mess_id')->constrained()->restrictOnDelete();
            $table->foreignId('membership_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_period_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type', 30); // DEPOSIT, DEDUCTION (F3); PAYMENT, FINE (F4/F12)
            $table->decimal('amount', 10, 2);
            $table->date('entry_date');
            $table->string('note', 255)->nullable();
            $table->foreignId('recorded_by_membership_id')->constrained('memberships')->restrictOnDelete();
            $table->string('reference_type', 100)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->timestamps();

            $table->index(['mess_id', 'membership_id', 'type'], 'ledger_entries_mess_member_type_idx');
            $table->index(['membership_id', 'billing_period_id', 'type'], 'ledger_entries_member_period_type_idx');
            $table->index(['mess_id', 'entry_date', 'id'], 'ledger_entries_mess_date_idx');
            $table->unique(['reference_type', 'reference_id'], 'ledger_entries_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
