<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_workflow_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('municipality_key', 64);
            $table->string('workflow', 64);
            $table->unsignedInteger('version');
            $table->longText('definition');
            $table->char('definition_hash', 64);
            $table->unsignedInteger('created_by');
            $table->timestamp('created_at');
            $table->unique(['municipality_key', 'workflow', 'version'], 'permit_workflow_definition_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_workflow_definitions');
    }
};
