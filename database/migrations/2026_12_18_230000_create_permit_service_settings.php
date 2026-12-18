<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_service_settings', function (Blueprint $table) {
            $table->string('service_key', 64)->primary();
            $table->foreignId('revision_id')->constrained('permit_rule_revisions')->restrictOnDelete();
            $table->string('storefront_label', 80);
            $table->boolean('visible');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_service_settings');
    }
};
