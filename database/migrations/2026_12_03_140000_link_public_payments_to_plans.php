<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::table('public_payments', function (Blueprint $table) {
            $table->foreignId('payment_id')->nullable()->unique()->constrained('payments')->restrictOnDelete();
            $table->foreignId('applied_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('plan_reversed_at')->nullable();
            $table->string('plan_reversal_error')->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('public_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_id');
            $table->dropConstrainedForeignId('applied_by_user_id');
            $table->dropColumn(['applied_at', 'plan_reversed_at', 'plan_reversal_error']);
        });
    }
};
