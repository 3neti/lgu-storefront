<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_permit_issuances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('authorization_id')->unique('permit_issuance_authorization_unique')->constrained('business_permit_authorizations')->restrictOnDelete();
            $table->string('permit_number', 100)->unique('permit_issuance_number_unique');
            $table->date('issued_on');
            $table->date('valid_from');
            $table->date('valid_until');
            $table->string('municipality');
            $table->string('signatory_name');
            $table->string('signatory_title');
            $table->longText('template_snapshot');
            $table->char('template_hash', 64);
            $table->longText('pdf_base64');
            $table->char('pdf_hash', 64);
            $table->unsignedInteger('issued_by');
            $table->string('issued_by_name');
            $table->timestamp('issued_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_permit_issuances');
    }
};
