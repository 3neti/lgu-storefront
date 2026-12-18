<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permit_commissioning_settings', function (Blueprint $table) {
            $table->foreignId('building_revision_id')->nullable()->constrained('permit_rule_revisions')->restrictOnDelete();
        });
        Schema::create('permit_building_documents', function (Blueprint $table) {
            $table->foreignId('application_id')->constrained('business_permit_applications')->restrictOnDelete();
            $table->string('kind', 32);
            $table->longText('pdf_base64');
            $table->char('fingerprint', 64);
            $table->primary(['application_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_building_documents');
        Schema::table('permit_commissioning_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('building_revision_id');
        });
    }
};
