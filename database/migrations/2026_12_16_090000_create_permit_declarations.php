<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_declarations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('business_permit_applications')->restrictOnDelete();
            $table->longText('declaration');
            $table->char('fingerprint', 64);
            $table->mediumText('signature_png');
            $table->timestamp('signed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_declarations');
    }
};
