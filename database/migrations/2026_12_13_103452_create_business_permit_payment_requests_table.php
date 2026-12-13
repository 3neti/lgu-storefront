<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_permit_payment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id')->unique()->constrained('business_permit_assessments')->restrictOnDelete();
            $table->char('assessment_hash', 64);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3)->default('PHP');
            $table->string('status', 32)->default('ready');
            $table->string('external_reference')->unique();
            $table->uuid('issue_key')->unique();
            $table->uuid('attempt_key')->unique();
            $table->text('binding_secret');
            $table->text('pay_code')->nullable();
            $table->string('attempt_reference')->nullable();
            $table->longText('qr_image')->nullable();
            $table->timestamp('qr_expires_at')->nullable();
            $table->timestamp('provider_confirmed_at')->nullable();
            $table->unsignedInteger('prepared_by');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_permit_payment_requests');
    }
};
