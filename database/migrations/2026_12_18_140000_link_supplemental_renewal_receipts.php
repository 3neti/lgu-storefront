<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_receipts', function (Blueprint $table) {
            $table->foreignId('renewal_adjustment_id')->nullable()->unique('permit_receipt_renewal_adjustment_unique')
                ->constrained('permit_renewal_treasury_adjustments', indexName: 'permit_receipt_renewal_adjustment_fk')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('business_permit_receipts', function (Blueprint $table) {
            $table->dropForeign('permit_receipt_renewal_adjustment_fk');
            $table->dropUnique('permit_receipt_renewal_adjustment_unique');
            $table->dropColumn('renewal_adjustment_id');
        });
    }
};
