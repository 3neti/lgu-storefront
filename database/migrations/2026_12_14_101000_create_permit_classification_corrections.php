<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_classification_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('business_permit_applications')->restrictOnDelete();
            $table->foreignId('work_id')->constrained('permit_office_work')->restrictOnDelete();
            $table->foreignId('revision_id')->constrained('permit_rule_revisions')->restrictOnDelete();
            $table->unsignedInteger('actor_id');
            $table->string('previous_sku');
            $table->string('corrected_sku');
            $table->string('corrected_name');
            $table->string('reason');
            $table->longText('effective_rules');
            $table->char('effective_hash', 64);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_classification_corrections');
    }
};
