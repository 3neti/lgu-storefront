<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permit_workflow_definitions', function (Blueprint $table) {
            $table->timestamp('published_at')->nullable();
            $table->unsignedInteger('published_by')->nullable();
        });
        Schema::create('permit_workflow_runs', function (Blueprint $table) {
            $table->foreignId('application_id')->primary()->constrained('business_permit_applications')->restrictOnDelete();
            $table->foreignId('definition_id')->constrained('permit_workflow_definitions')->restrictOnDelete();
            $table->char('definition_hash', 64);
            $table->string('step', 64);
            $table->unsignedInteger('sequence');
            $table->timestamp('completed_at')->nullable();
        });
        Schema::create('permit_workflow_tasks', function (Blueprint $table) {
            $table->foreignId('application_id')->constrained('permit_workflow_runs', 'application_id')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('step', 64);
            $table->string('assignment', 64);
            $table->string('outcome', 64)->nullable();
            $table->unsignedBigInteger('evidence_id')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('completed_at')->nullable();
            $table->primary(['application_id', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_workflow_tasks');
        Schema::dropIfExists('permit_workflow_runs');
        Schema::table('permit_workflow_definitions', function (Blueprint $table) {
            $table->dropColumn(['published_at', 'published_by']);
        });
    }
};
