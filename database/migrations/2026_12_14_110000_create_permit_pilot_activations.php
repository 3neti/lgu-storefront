<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_pilot_activations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('revision_id')->constrained('permit_rule_revisions')->restrictOnDelete();
            $table->foreignId('office_definition_id')->nullable()->constrained('permit_workflow_definitions')->restrictOnDelete();
            $table->longText('instant_policies');
            $table->char('policy_hash', 64);
            $table->string('authority_reference', 120);
            $table->unsignedInteger('activated_by');
            $table->timestamp('activated_at');
        });
        Schema::table('permit_application_rule_pins', function (Blueprint $table) {
            $table->foreignId('pilot_activation_id')->nullable()->constrained('permit_pilot_activations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('permit_application_rule_pins', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pilot_activation_id');
        });
        Schema::dropIfExists('permit_pilot_activations');
    }
};
