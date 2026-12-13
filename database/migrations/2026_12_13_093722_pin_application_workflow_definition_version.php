<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_permit_applications', function (Blueprint $table) {
            $table->unsignedInteger('workflow_version')->default(1);
            $table->char('workflow_definition_hash', 64)->default('c129e4385c854ae76062a1b879f84d92a0a6d6d352f3523c47eeb36b099517f9');
        });
        Schema::table('business_permit_application_events', function (Blueprint $table) {
            $table->unsignedInteger('workflow_version')->default(1);
            $table->char('workflow_definition_hash', 64)->default('c129e4385c854ae76062a1b879f84d92a0a6d6d352f3523c47eeb36b099517f9');
        });
    }

    public function down(): void
    {
        Schema::table('business_permit_application_events', fn (Blueprint $table) => $table->dropColumn(['workflow_version', 'workflow_definition_hash']));
        Schema::table('business_permit_applications', fn (Blueprint $table) => $table->dropColumn(['workflow_version', 'workflow_definition_hash']));
    }
};
