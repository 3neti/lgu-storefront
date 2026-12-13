<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_permit_collections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->unique('permit_collection_payment_unique')->constrained('business_permit_payment_requests')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->char('assessment_hash', 64);
            $table->string('provider_reference');
            $table->unsignedInteger('recorded_by');
            $table->string('recorded_by_name');
            $table->timestamp('recorded_at');
        });

        Schema::create('business_permit_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_id')->unique('permit_receipt_collection_unique')->constrained('business_permit_collections')->restrictOnDelete();
            $table->string('receipt_number', 100)->unique('permit_receipt_number_unique');
            $table->date('receipt_date');
            $table->unsignedInteger('recorded_by');
            $table->string('recorded_by_name');
            $table->timestamp('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_permit_receipts');
        Schema::dropIfExists('business_permit_collections');
    }
};
