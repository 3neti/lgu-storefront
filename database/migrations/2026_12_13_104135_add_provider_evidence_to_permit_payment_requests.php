<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_payment_requests', function (Blueprint $table) {
            $table->bigInteger('provider_target_minor')->nullable();
            $table->bigInteger('provider_collected_minor')->nullable();
            $table->timestamp('provider_checked_at')->nullable();
        });
        Schema::create('business_permit_payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('business_permit_payment_requests')->restrictOnDelete();
            $table->string('action', 32);
            $table->string('actor_type', 20);
            $table->unsignedInteger('actor_id');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_permit_payment_events');
        Schema::table('business_permit_payment_requests', fn (Blueprint $table) => $table->dropColumn(['provider_target_minor', 'provider_collected_minor', 'provider_checked_at']));
    }
};
