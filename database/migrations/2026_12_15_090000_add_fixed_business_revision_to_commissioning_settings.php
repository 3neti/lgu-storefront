<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permit_commissioning_settings', function (Blueprint $table) {
            $table->foreignId('fixed_business_revision_id')->nullable()
                ->constrained('permit_rule_revisions', indexName: 'permit_comm_fixed_lob_revision_fk')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('permit_commissioning_settings', function (Blueprint $table) {
            $table->dropForeign('permit_comm_fixed_lob_revision_fk');
            $table->dropColumn('fixed_business_revision_id');
        });
    }
};
