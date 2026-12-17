<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_applications', function (Blueprint $table) {
            $table->foreignId('renews_issuance_id')->nullable()->unique()->constrained('business_permit_issuances')->restrictOnDelete();
            $table->unsignedSmallInteger('renewal_receipts_year')->nullable();
            $table->unsignedBigInteger('renewal_receipts_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_permit_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('renews_issuance_id');
            $table->dropColumn(['renewal_receipts_year', 'renewal_receipts_minor']);
        });
    }
};
