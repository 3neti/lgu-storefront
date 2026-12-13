<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_starter_roles', function (Blueprint $table) {
            $table->id();
            $table->string('municipality_key', 64);
            $table->string('template_code', 64);
            $table->unsignedInteger('role_id')->nullable();
            $table->foreign('role_id')->references('id')->on('roles')->nullOnDelete();
            $table->unique(['municipality_key', 'template_code'], 'permit_starter_role_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_starter_roles');
    }
};
