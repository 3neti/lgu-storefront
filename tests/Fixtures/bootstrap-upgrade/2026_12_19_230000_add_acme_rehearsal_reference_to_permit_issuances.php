<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_issuances', function (Blueprint $table) {
            $table->string('acme_rehearsal_reference')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_permit_issuances', function (Blueprint $table) {
            $table->dropColumn('acme_rehearsal_reference');
        });
    }
};
