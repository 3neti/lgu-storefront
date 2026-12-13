<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_instant_checkouts', function (Blueprint $table) {
            $table->foreignId('application_id')->primary()->constrained('business_permit_applications')->restrictOnDelete();
            $table->foreignId('payment_id')->unique()->constrained('business_permit_payment_requests')->restrictOnDelete();
            $table->text('policy');
            $table->char('policy_hash', 64);
            $table->longText('receipt_pdf')->nullable();
            $table->char('receipt_hash', 64)->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('exception')->nullable();
        });
        Schema::create('permit_receipt_stock', function (Blueprint $table) {
            $table->id();
            $table->string('pool', 64)->index();
            $table->string('number', 100)->unique();
            $table->foreignId('receipt_id')->nullable()->unique()->constrained('business_permit_receipts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_receipt_stock');
        Schema::dropIfExists('permit_instant_checkouts');
    }
};
