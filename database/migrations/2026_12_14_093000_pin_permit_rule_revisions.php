<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_application_rule_pins', function (Blueprint $table) {
            $table->foreignId('application_id')->primary()->constrained('business_permit_applications')->restrictOnDelete();
            $table->foreignId('revision_id')->constrained('permit_rule_revisions')->restrictOnDelete();
            $table->foreignId('definition_id')->nullable()->constrained('permit_workflow_definitions')->restrictOnDelete();
            $table->char('fingerprint', 64);
            $table->boolean('premises_altered')->nullable();
            $table->longText('effective_rules');
            $table->char('effective_hash', 64);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_application_rule_pins');
    }
};
