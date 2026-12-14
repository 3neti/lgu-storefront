<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_rule_revisions', function (Blueprint $table) {
            $table->id();
            $table->string('municipality_key', 64);
            $table->char('fingerprint', 64);
            $table->longText('rules');
            $table->unsignedInteger('published_by');
            $table->timestamp('published_at');
            $table->unique(['municipality_key', 'fingerprint']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_rule_revisions');
    }
};
