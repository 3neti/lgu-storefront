<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_building_document_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('business_permit_applications')->restrictOnDelete();
            $table->foreignId('work_id')->constrained('permit_office_work')->restrictOnDelete();
            $table->string('kind', 32);
            $table->char('previous_hash', 64);
            $table->text('reason');
            $table->unsignedInteger('requested_by');
            $table->string('requested_by_name');
            $table->timestamp('requested_at');
            $table->longText('replacement_pdf_base64')->nullable();
            $table->char('replacement_hash', 64)->nullable();
            $table->timestamp('resubmitted_at')->nullable();
            $table->index(['application_id', 'resubmitted_at'], 'building_document_pending_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_building_document_corrections');
    }
};
