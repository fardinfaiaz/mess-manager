<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When the refund or the debt was actually paid. Null means nothing had to be paid.
        Schema::table('move_out_requests', function (Blueprint $table) {
            $table->timestamp('payment_settled_at')->nullable()->after('settled_at');
        });
    }

    public function down(): void
    {
        Schema::table('move_out_requests', function (Blueprint $table) {
            $table->dropColumn('payment_settled_at');
        });
    }
};
