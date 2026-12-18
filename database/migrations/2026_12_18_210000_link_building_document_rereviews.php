<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permit_building_document_corrections', function (Blueprint $table) {
            $table->foreignId('superseded_assessment_id')->nullable()->unique('building_correction_assessment_unique')
                ->constrained('business_permit_assessments', indexName: 'building_correction_assessment_fk')->restrictOnDelete();
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->string('review_reference')->nullable();
            $table->timestamp('reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('permit_building_document_corrections', function (Blueprint $table) {
            $table->dropForeign('building_correction_assessment_fk');
            $table->dropColumn(['superseded_assessment_id', 'reviewed_by', 'review_reference', 'reviewed_at']);
        });
    }
};
