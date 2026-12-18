<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permit_commissioning_settings', function (Blueprint $table) {
            $table->foreignId('excavation_revision_id')->nullable()->constrained('permit_rule_revisions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('permit_commissioning_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('excavation_revision_id');
        });
    }
};
