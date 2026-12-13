<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_permit_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->unique()->constrained('business_permit_applications')->restrictOnDelete();
            $table->string('status', 32)->default('draft');
            $table->char('currency', 3)->default('PHP');
            $table->decimal('submitted_total', 14, 2)->nullable();
            $table->unsignedInteger('prepared_by');
            $table->unsignedInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('business_permit_assessment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id')->constrained('business_permit_assessments')->restrictOnDelete();
            $table->string('description');
            $table->decimal('amount', 12, 2);
            $table->string('source_reference');
            $table->unsignedInteger('added_by');
            $table->timestamp('voided_at')->nullable();
            $table->unsignedInteger('voided_by')->nullable();
            $table->timestamp('created_at');
        });
        Schema::create('business_permit_assessment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id')->constrained('business_permit_assessments')->restrictOnDelete();
            $table->string('action', 32);
            $table->foreignId('line_id')->nullable()->constrained('business_permit_assessment_lines')->restrictOnDelete();
            $table->unsignedInteger('actor_id');
            $table->string('actor_name');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_permit_assessment_events');
        Schema::dropIfExists('business_permit_assessment_lines');
        Schema::dropIfExists('business_permit_assessments');
    }
};
