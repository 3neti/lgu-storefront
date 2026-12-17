<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_renewal_treasury_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->unique()->constrained('business_permit_payment_requests', indexName: 'renewal_adjustment_payment_fk')->restrictOnDelete();
            $table->foreignId('application_id')->unique()->constrained('business_permit_applications', indexName: 'renewal_adjustment_application_fk')->restrictOnDelete();
            $table->foreignId('collection_id')->constrained('business_permit_collections', indexName: 'renewal_adjustment_collection_fk')->restrictOnDelete();
            $table->foreignId('revision_id')->constrained('permit_rule_revisions', indexName: 'renewal_adjustment_revision_fk')->restrictOnDelete();
            $table->char('assessment_hash', 64);
            $table->longText('evidence');
            $table->char('evidence_hash', 64);
            $table->unsignedBigInteger('original_minor');
            $table->unsignedBigInteger('revised_minor');
            $table->bigInteger('delta_minor');
            $table->string('status', 32);
            $table->string('reason', 1000);
            $table->unsignedInteger('recorded_by');
            $table->string('recorded_by_name');
            $table->string('simulation_reference', 64)->nullable()->unique();
            $table->unsignedInteger('qr_requested_by')->nullable();
            $table->unsignedInteger('confirmed_by')->nullable();
            $table->unsignedBigInteger('confirmed_minor')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_renewal_treasury_adjustments');
    }
};
