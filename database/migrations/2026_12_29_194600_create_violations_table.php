<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('violations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mess_id')->constrained()->restrictOnDelete();
            $table->foreignId('house_rule_id')->constrained('house_rules')->restrictOnDelete();
            $table->foreignId('membership_id')->constrained('memberships')->restrictOnDelete();
            $table->foreignId('task_assignment_id')->nullable()->constrained('task_assignments')->nullOnDelete();
            $table->foreignId('recorded_by_membership_id')->constrained('memberships')->restrictOnDelete();
            $table->date('date');
            $table->text('note')->nullable();
            $table->decimal('fine_amount', 10, 2)->default('0.00');
            $table->string('status', 20)->default('recorded');
            $table->boolean('fine_posted')->default(false);
            $table->timestamp('fine_applied_at')->nullable();
            $table->foreignId('applied_by_membership_id')->nullable()->constrained('memberships')->restrictOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by_membership_id')->nullable()->constrained('memberships')->restrictOnDelete();
            $table->string('reversal_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['mess_id', 'status', 'date'], 'violations_mess_status_date_idx');
            $table->index(['membership_id', 'status', 'fine_posted'], 'violations_member_status_posted_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('violations');
    }
};
