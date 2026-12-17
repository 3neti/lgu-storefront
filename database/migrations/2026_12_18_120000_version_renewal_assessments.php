<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_assessments', function (Blueprint $table) {
            $table->unsignedInteger('revision')->default(1);
            $table->unique(['application_id', 'revision'], 'permit_assessment_application_revision_unique');
        });
        Schema::table('business_permit_assessments', fn (Blueprint $table) => $table->dropUnique(['application_id']));
    }

    public function down(): void
    {
        Schema::table('business_permit_assessments', function (Blueprint $table) {
            $table->unique('application_id');
            $table->dropUnique('permit_assessment_application_revision_unique');
            $table->dropColumn('revision');
        });
    }
};
