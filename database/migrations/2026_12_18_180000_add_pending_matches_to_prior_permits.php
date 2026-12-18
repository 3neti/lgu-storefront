<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permit_prior_imports', function (Blueprint $table) {
            $table->unsignedInteger('customer_id')->nullable()->change();
            $table->string('register_email')->nullable();
            $table->unsignedInteger('matched_by')->nullable();
            $table->timestamp('matched_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('permit_prior_imports')->whereNull('customer_id')->exists()) {
            throw new RuntimeException('Resolve pending prior-permit matches before rolling back.');
        }

        Schema::table('permit_prior_imports', function (Blueprint $table) {
            $table->unsignedInteger('customer_id')->nullable(false)->change();
            $table->dropColumn(['register_email', 'matched_by', 'matched_at']);
        });
    }
};
