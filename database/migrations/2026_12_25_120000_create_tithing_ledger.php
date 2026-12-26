<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void {
        if (!Schema::hasTable('tithe_tracking')) Schema::create('tithe_tracking', function (Blueprint $t) {
            $t->unsignedInteger('id')->primary();
            $t->timestamp('started_at')->nullable();
            $t->unsignedBigInteger('historical_estimate')->default(0);
            $t->timestamp('last_recorded_at')->nullable();
            $t->timestamp('outstanding_since')->nullable();
        });
        DB::table('tithe_tracking')->insertOrIgnore(['id'=>1]);
        Schema::create('tithe_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('financial_transaction_id')->unique()->constrained()->restrictOnDelete();
            $t->date('income_date');
            $t->string('description', 500);
            $t->bigInteger('income')->default(0);
            $t->bigInteger('accrued')->default(0);
            $t->unsignedBigInteger('remaining')->default(0);
            $t->boolean('historical')->default(false);
            $t->timestamp('reversal_detected_at')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('tithe_records', function (Blueprint $t) {
            $t->id();
            $t->uuid('submission_key')->unique();
            $t->unsignedBigInteger('amount');
            $t->unsignedBigInteger('balance_before');
            $t->unsignedBigInteger('balance_after');
            $t->string('note',1000)->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('tithe_record_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tithe_record_id')->constrained()->restrictOnDelete();
            $t->foreignId('tithe_entry_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('amount');
        });
    }
    public function down(): void {
        Schema::dropIfExists('tithe_record_entries');
        Schema::dropIfExists('tithe_records');
        Schema::dropIfExists('tithe_entries');
        Schema::dropIfExists('tithe_tracking');
    }
};
