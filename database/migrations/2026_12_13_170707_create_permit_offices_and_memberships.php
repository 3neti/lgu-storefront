<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_offices', function (Blueprint $table) {
            $table->id();
            $table->string('municipality_key', 64);
            $table->string('code', 64);
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['municipality_key', 'code'], 'permit_office_municipality_code_unique');
        });

        Schema::create('permit_office_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('office_id')->constrained('permit_offices')->restrictOnDelete();
            $table->unsignedInteger('admin_id');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->foreign('admin_id')->references('id')->on('admins')->restrictOnDelete();
            $table->unique(['office_id', 'admin_id'], 'permit_office_member_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_office_memberships');
        Schema::dropIfExists('permit_offices');
    }
};
