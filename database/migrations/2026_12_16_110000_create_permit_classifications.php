<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_classifications', function (Blueprint $table) {
            $table->string('code', 80)->primary();
            $table->string('name', 120);
        });

        DB::table('permit_classifications')->insert([
            ['code' => 'MAYOR-EGG-DEALER', 'name' => 'Egg Dealer'],
            ['code' => 'MAYOR-FRESH-FISH-RETAILER', 'name' => 'Fresh Fish Retailer'],
        ]);

        Schema::table('business_permit_applications', function (Blueprint $table) {
            $table->json('classification_selection')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_permit_applications', function (Blueprint $table) {
            $table->dropColumn('classification_selection');
        });
        Schema::dropIfExists('permit_classifications');
    }
};
