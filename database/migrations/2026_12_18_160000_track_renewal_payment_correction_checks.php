<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_payment_requests', function (Blueprint $table) {
            $table->timestamp('renewal_correction_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_permit_payment_requests', fn (Blueprint $table) => $table->dropColumn('renewal_correction_started_at'));
    }
};
