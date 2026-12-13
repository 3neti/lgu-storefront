<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_commissioning_settings', function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->longText('published')->nullable();
            $table->longText('draft')->nullable();
            $table->char('review_token', 64)->nullable();
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->unsignedInteger('published_by')->nullable();
            $table->timestamp('published_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_commissioning_settings');
    }
};
