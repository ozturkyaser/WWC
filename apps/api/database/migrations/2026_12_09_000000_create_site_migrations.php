<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_migrations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('site_id');
            $table->string('status', 32)->default('pairing');
            $table->string('outcome', 32)->nullable();
            $table->string('approval_status', 32)->default('none');
            $table->timestamp('approval_expires_at')->nullable();
            $table->timestamp('switch_authorized_at')->nullable();
            $table->string('pair_code_hash', 64)->nullable();
            $table->timestamp('pair_code_expires_at')->nullable();
            $table->text('pair_secret_encrypted')->nullable();
            $table->string('source_url')->nullable();
            $table->string('source_path')->nullable();
            $table->string('target_url');
            $table->json('preserve')->nullable();
            $table->json('settings')->nullable();
            $table->json('report')->nullable();
            $table->json('backup')->nullable();
            $table->json('audit')->nullable();
            $table->unsignedInteger('stage_attempts')->default(0);
            $table->timestamp('warnings_acknowledged_at')->nullable();
            $table->timestamp('maintenance_started_at')->nullable();
            $table->timestamp('switched_at')->nullable();
            $table->timestamp('cleanup_after')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['site_id', 'status']);
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('site_id')->references('id')->on('sites')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_migrations');
    }
};
