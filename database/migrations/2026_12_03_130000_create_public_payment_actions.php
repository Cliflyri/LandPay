<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('public_payment_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('public_payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('admin_name');
            $table->uuid('uuid')->unique();
            $table->string('type', 10);
            $table->unsignedBigInteger('amount');
            $table->string('reason', 192);
            $table->string('status', 20)->default('processing');
            $table->json('request_payload')->nullable();
            $table->string('provider_refund_id')->nullable()->unique();
            $table->string('result')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['public_payment_id','type']);
            $table->index(['status','updated_at']);
        });
    }
    public function down(): void { Schema::dropIfExists('public_payment_actions'); }
};
