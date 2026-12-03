<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('public_payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('payer_name', 120);
            $table->string('payer_email');
            $table->text('purpose');
            $table->unsignedBigInteger('base_amount');
            $table->unsignedBigInteger('processing_fee_amount');
            $table->unsignedBigInteger('amount');
            $table->string('card_type', 20);
            $table->json('fee_rules');
            $table->string('environment', 10);
            $table->string('location_id');
            $table->string('status', 30)->index();
            $table->string('provider_payment_id')->nullable()->unique();
            $table->text('status_message')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->index(['payer_email', 'status']);
        });
        Schema::create('public_payment_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('public_payment_id')->constrained()->restrictOnDelete();
            $table->string('audience', 10);
            $table->string('recipient');
            $table->string('status', 15)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['public_payment_id', 'audience']);
        });
        Schema::table('admin_notices', function (Blueprint $table) {
            $table->foreignId('public_payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['public_payment_id', 'type']);
        });
    }
    public function down(): void
    {
        Schema::table('admin_notices', function (Blueprint $table) {
            $table->dropUnique(['public_payment_id', 'type']);
            $table->dropConstrainedForeignId('public_payment_id');
        });
        Schema::dropIfExists('public_payment_emails');
        Schema::dropIfExists('public_payments');
    }
};
