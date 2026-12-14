<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permit_pilot_activations', function (Blueprint $table) {
            $table->unsignedInteger('rehearsal_customer_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('permit_pilot_activations', function (Blueprint $table) {
            $table->dropColumn('rehearsal_customer_id');
        });
    }
};
