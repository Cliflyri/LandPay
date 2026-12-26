<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('sale_completion_decisions',function(Blueprint $t){
            $t->id();
            $t->foreignId('payment_plan_id')->unique()->constrained()->restrictOnDelete();
            $t->string('mode',20)->default('automatic');
            $t->date('completion_date')->nullable();
            $t->string('reason',1000);
            $t->unsignedBigInteger('financial_revision')->default(0);
            $t->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('sale_completion_decisions'); }
};
