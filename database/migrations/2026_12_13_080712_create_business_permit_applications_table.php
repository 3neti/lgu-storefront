<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_permit_applications', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('customer_id')->index();
            $table->string('fee_sku');
            $table->string('fee_name');
            $table->string('business_name')->nullable();
            $table->string('owner_name')->nullable();
            $table->string('business_address')->nullable();
            $table->string('nature_of_business')->nullable();
            $table->string('contact_number')->nullable();
            $table->timestamps();
            $table->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_permit_applications');
    }
};
