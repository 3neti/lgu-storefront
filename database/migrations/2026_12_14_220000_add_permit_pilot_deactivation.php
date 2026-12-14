<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permit_pilot_activations', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->unsignedInteger('deactivated_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('permit_pilot_activations', function (Blueprint $table) {
            $table->dropColumn(['expires_at', 'deactivated_at', 'deactivated_by']);
        });
    }
};
