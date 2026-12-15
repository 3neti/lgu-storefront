<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_pdf_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->mediumText('background_base64');
            $table->char('background_hash', 64);
            $table->text('field_map');
            $table->char('field_map_hash', 64);
            $table->unsignedBigInteger('created_by');
            $table->timestamp('created_at');
            $table->unsignedBigInteger('published_by')->nullable();
            $table->timestamp('published_at')->nullable();
        });

        Schema::create('permit_pdf_template_selection', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->foreignId('template_id')->nullable()->constrained('permit_pdf_templates')->restrictOnDelete();
            $table->unsignedBigInteger('selected_by')->nullable();
            $table->timestamp('selected_at')->nullable();
        });

        DB::table('permit_pdf_template_selection')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_pdf_template_selection');
        Schema::dropIfExists('permit_pdf_templates');
    }
};
