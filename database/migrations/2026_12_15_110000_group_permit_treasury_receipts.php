<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_assessment_lines', function (Blueprint $table) {
            $table->string('receipt_group', 48)->nullable();
        });
        Schema::table('business_permit_collections', function (Blueprint $table) {
            $table->text('receipt_allocations')->nullable();
            $table->timestamp('receipt_completed_at')->nullable();
        });
        Schema::table('business_permit_receipts', function (Blueprint $table) {
            $table->string('receipt_group', 48)->default('general');
            $table->unsignedBigInteger('amount_minor')->nullable();
            $table->unique(['collection_id', 'receipt_group'], 'permit_receipt_group_unique');
        });
        Schema::table('business_permit_receipts', function (Blueprint $table) {
            $table->dropUnique('permit_receipt_collection_unique');
        });

        DB::table('business_permit_collections')->whereExists(fn ($query) => $query
            ->selectRaw('1')->from('business_permit_receipts')
            ->whereColumn('business_permit_receipts.collection_id', 'business_permit_collections.id'))
            ->update(['receipt_completed_at' => DB::table('business_permit_receipts')
                ->select('recorded_at')->whereColumn('collection_id', 'business_permit_collections.id')]);
    }

    public function down(): void
    {
        Schema::table('business_permit_receipts', function (Blueprint $table) {
            $table->unique('collection_id', 'permit_receipt_collection_unique');
        });
        Schema::table('business_permit_receipts', function (Blueprint $table) {
            $table->dropUnique('permit_receipt_group_unique');
            $table->dropColumn(['receipt_group', 'amount_minor']);
        });
        Schema::table('business_permit_collections', fn (Blueprint $table) => $table->dropColumn(['receipt_allocations', 'receipt_completed_at']));
        Schema::table('business_permit_assessment_lines', fn (Blueprint $table) => $table->dropColumn('receipt_group'));
    }
};
