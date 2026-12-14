<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_office_delegations', function (Blueprint $table) {
            $table->foreignId('office_id')->primary()->constrained('permit_offices')->restrictOnDelete();
            $table->unsignedInteger('admin_id');
            $table->unsignedInteger('authorized_by');
            $table->string('authority_reference');
            $table->timestamp('created_at');
        });

        Schema::create('permit_office_assignment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_id')->constrained('permit_office_work')->restrictOnDelete();
            $table->unsignedInteger('actor_id');
            $table->string('kind', 20);
            $table->unsignedInteger('assignee_id')->nullable();
            $table->string('reason');
            $table->string('authority_reference')->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_office_assignment_events');
        Schema::dropIfExists('permit_office_delegations');
    }
};
