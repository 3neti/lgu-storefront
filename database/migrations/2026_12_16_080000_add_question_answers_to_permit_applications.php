<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_applications', function (Blueprint $table) {
            $table->foreignId('question_revision_id')->nullable()->constrained('permit_question_revisions', indexName: 'permit_application_questions_fk')->restrictOnDelete();
            $table->json('question_answers')->nullable();
            $table->uuid('question_intake_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('business_permit_applications', function (Blueprint $table) {
            $table->dropForeign('permit_application_questions_fk');
            $table->dropUnique(['question_intake_id']);
            $table->dropColumn(['question_revision_id', 'question_answers', 'question_intake_id']);
        });
    }
};
