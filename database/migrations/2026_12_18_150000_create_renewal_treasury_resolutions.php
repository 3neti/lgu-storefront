<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_renewal_treasury_resolutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('adjustment_id')->unique()->constrained('permit_renewal_treasury_adjustments', indexName: 'renewal_resolution_adjustment_fk')->restrictOnDelete();
            $table->string('disposition', 16);
            $table->string('reference', 100)->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedInteger('recorded_by');
            $table->string('recorded_by_name');
            $table->timestamp('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_renewal_treasury_resolutions');
    }
};
