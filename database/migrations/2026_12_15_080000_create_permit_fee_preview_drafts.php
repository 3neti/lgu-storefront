<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_fee_preview_drafts', function (Blueprint $table) {
            $table->id();
            $table->string('municipality_key', 64);
            $table->string('name', 120);
            $table->longText('rules');
            $table->char('fingerprint', 64);
            $table->unsignedInteger('created_by');
            $table->timestamps();
            $table->unique(['municipality_key', 'fingerprint']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_fee_preview_drafts');
    }
};
