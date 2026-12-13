<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_permit_application_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('business_permit_applications')->restrictOnDelete();
            $table->string('from_status', 32);
            $table->string('to_status', 32);
            $table->string('actor_type', 20);
            $table->unsignedInteger('actor_id');
            $table->string('actor_name');
            $table->text('note')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_permit_application_events');
    }
};
