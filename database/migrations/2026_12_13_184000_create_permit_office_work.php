<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_office_routings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->unique()->constrained('business_permit_applications')->restrictOnDelete();
            $table->unsignedInteger('routed_by');
            $table->string('context');
            $table->timestamp('created_at');
        });
        Schema::create('permit_office_work', function (Blueprint $table) {
            $table->id();
            $table->foreignId('routing_id')->constrained('permit_office_routings')->restrictOnDelete();
            $table->foreignId('office_id')->constrained('permit_offices')->restrictOnDelete();
            $table->string('office_name');
            $table->string('instructions');
            $table->decimal('amount', 12, 2)->nullable();
            $table->string('order_reference')->nullable();
            $table->unsignedInteger('ordered_by')->nullable();
            $table->timestamp('ordered_at')->nullable();
            $table->foreignId('receipt_id')->nullable()->constrained('business_permit_receipts')->restrictOnDelete();
            $table->unsignedInteger('certified_by')->nullable();
            $table->string('certification_note')->nullable();
            $table->timestamp('certified_at')->nullable();
            $table->unique(['routing_id', 'office_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_office_work');
        Schema::dropIfExists('permit_office_routings');
    }
};
