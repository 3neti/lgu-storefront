<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_issuances', function (Blueprint $table) {
            $table->char('verification_reference', 32)->nullable()->unique('permit_verification_reference_unique');
            $table->char('verification_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_permit_issuances', function (Blueprint $table) {
            $table->dropUnique('permit_verification_reference_unique');
            $table->dropColumn(['verification_reference', 'verification_hash']);
        });
    }
};
