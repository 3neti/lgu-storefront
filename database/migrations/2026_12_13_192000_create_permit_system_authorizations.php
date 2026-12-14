<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_system_authorizations', function (Blueprint $table) {
            $table->foreignId('application_id')->primary()->constrained('business_permit_applications')->restrictOnDelete();
            $table->foreignId('definition_id')->constrained('permit_workflow_definitions')->restrictOnDelete();
            $table->string('actor', 100);
            $table->string('authority_reference', 120);
            $table->char('policy_hash', 64);
            $table->decimal('amount', 12, 2);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_system_authorizations');
    }
};
