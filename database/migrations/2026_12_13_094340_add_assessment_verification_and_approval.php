<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_assessments', function (Blueprint $table) {
            $table->longText('snapshot_data')->nullable();
            $table->char('snapshot_hash', 64)->nullable();
            $table->unsignedInteger('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->char('verified_hash', 64)->nullable();
            $table->unsignedInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->char('approved_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_permit_assessments', function (Blueprint $table) {
            $table->dropColumn(['snapshot_data', 'snapshot_hash', 'verified_by', 'verified_at', 'verified_hash', 'approved_by', 'approved_at', 'approved_hash']);
        });
    }
};
