<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_permit_authorizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->unique('permit_authorization_application_unique')->constrained('business_permit_applications')->restrictOnDelete();
            $table->foreignId('receipt_id')->unique('permit_authorization_receipt_unique')->constrained('business_permit_receipts')->restrictOnDelete();
            $table->string('authorization_reference');
            $table->char('evidence_hash', 64);
            $table->unsignedInteger('authorized_by');
            $table->string('authorized_by_name');
            $table->timestamp('authorized_at');
            $table->string('permit_number', 100)->nullable()->unique('permit_release_number_unique');
            $table->string('released_to')->nullable();
            $table->unsignedInteger('released_by')->nullable();
            $table->string('released_by_name')->nullable();
            $table->timestamp('released_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_permit_authorizations');
    }
};
