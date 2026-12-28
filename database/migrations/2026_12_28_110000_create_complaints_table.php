<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('complaints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mess_id')->constrained();
            $table->foreignId('membership_id')->constrained();
            $table->enum('type', ['complaint', 'feedback', 'suggestion']);
            $table->string('subject', 150);
            $table->text('body');
            $table->enum('status', ['open', 'in_review', 'resolved', 'dismissed', 'withdrawn'])->default('open');
            $table->text('response')->nullable();
            $table->foreignId('responded_by')->nullable()->constrained('users');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['mess_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('complaints');
    }
};
