<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_prior_imports', function (Blueprint $table) {
            $table->id();
            $table->string('permit_number', 100)->unique();
            $table->unsignedInteger('customer_id')->index();
            $table->unsignedInteger('imported_by');
            $table->string('source_reference', 160);
            $table->date('issued_on');
            $table->date('valid_until');
            $table->json('details');
            $table->json('activities');
            $table->timestamp('imported_at');
        });

        Schema::table('business_permit_applications', function (Blueprint $table) {
            $table->foreignId('renews_prior_import_id')->nullable()->unique()->constrained('permit_prior_imports')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('business_permit_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('renews_prior_import_id');
        });
        Schema::dropIfExists('permit_prior_imports');
    }
};
