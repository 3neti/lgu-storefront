<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_inbox_reads', function (Blueprint $table) {
            $table->unsignedInteger('customer_id');
            $table->foreign('customer_id')->references('id')->on('customers')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->unsignedBigInteger('reference');
            $table->timestamp('read_at');
            $table->primary(['customer_id', 'kind', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_inbox_reads');
    }
};
