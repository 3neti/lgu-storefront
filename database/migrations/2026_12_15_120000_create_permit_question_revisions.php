<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_question_revisions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->mediumText('workbook_values');
            $table->mediumText('questions');
            $table->char('fingerprint', 64);
            $table->unsignedInteger('created_by');
            $table->timestamp('created_at');
            $table->unsignedInteger('published_by')->nullable();
            $table->timestamp('published_at')->nullable();
        });
        Schema::table('permit_commissioning_settings', function (Blueprint $table) {
            $table->foreignId('question_revision_id')->nullable()
                ->constrained('permit_question_revisions', indexName: 'permit_comm_question_revision_fk')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('permit_commissioning_settings', function (Blueprint $table) {
            $table->dropForeign('permit_comm_question_revision_fk');
            $table->dropColumn('question_revision_id');
        });
        Schema::dropIfExists('permit_question_revisions');
    }
};
