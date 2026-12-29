<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('public_payments', 'payment_id')) {
            throw new RuntimeException('Run the existing public-payment migrations before adding application history.');
        }
        Schema::create('public_payment_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('public_payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->unique()->constrained()->restrictOnDelete();
            $table->uuid('request_key')->unique();
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('processing_fee_amount')->default(0);
            $table->foreignId('applied_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at');
            $table->timestamp('canceled_at')->nullable();
            $table->foreignId('canceled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancellation_reason', 500)->nullable();
        });
        $this->backfill();
    }
    public function backfill(): void
    {
        DB::table('public_payments')->whereNotNull('payment_id')->orderBy('id')->chunkById(200, function ($payments) {
            foreach ($payments as $payment) {
                $transaction = DB::table('payments')->where('id', $payment->payment_id)->value('financial_transaction_id');
                $reversal = DB::table('financial_transactions')->where('reversal_of_transaction_id', $transaction)->first();
                DB::table('public_payment_applications')->insert([
                    'public_payment_id'=>$payment->id, 'payment_id'=>$payment->payment_id,
                    'request_key'=>$payment->uuid, 'amount'=>$payment->base_amount,
                    'processing_fee_amount'=>$payment->processing_fee_amount,
                    'applied_by_user_id'=>$payment->applied_by_user_id,
                    'applied_at'=>$payment->applied_at ?? $payment->updated_at,
                    'canceled_at'=>$reversal?->posted_at,
                    'canceled_by_user_id'=>$reversal?->posted_by_user_id,
                    'cancellation_reason'=>$reversal ? 'Existing payment reversal' : null,
                ]);
            }
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('public_payment_applications');
    }
};
