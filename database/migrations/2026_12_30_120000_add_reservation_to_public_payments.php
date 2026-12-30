<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('public_payments', fn (Blueprint $table) => $table->json('reservation')->nullable()); }
    public function down(): void { Schema::table('public_payments', fn (Blueprint $table) => $table->dropColumn('reservation')); }
};
