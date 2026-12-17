<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_applications', function (Blueprint $table) {
            $table->json('renewal_activity_receipts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_permit_applications', fn (Blueprint $table) => $table->dropColumn('renewal_activity_receipts'));
    }
};
