<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_api_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('api_client_id')->nullable()->index();
            $table->string('user_id', 64)->nullable();
            $table->unsignedBigInteger('token_id')->nullable()->index();
            $table->string('token_name')->nullable();
            $table->unsignedBigInteger('permission_group_id')->nullable();
            $table->string('http_method', 10);
            $table->string('path', 2048);
            $table->string('version', 16)->nullable();
            $table->json('resources')->nullable();
            $table->json('operations')->nullable();
            $table->unsignedSmallInteger('response_status');
            $table->string('ip_address', 45)->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->unsignedInteger('rate_limit_remaining')->nullable();
            $table->unsignedBigInteger('quota_used')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('requested_at')->index();
        });

        Schema::create('core_api_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 191);
            $table->string('key', 191);
            $table->char('fingerprint', 64);
            $table->string('state', 16);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->unique(['scope', 'key']);
        });

        Schema::create('core_api_quota_usage', function (Blueprint $table) {
            $table->id();
            $table->string('actor_key', 191);
            $table->string('period', 8);
            $table->date('period_start');
            $table->unsignedBigInteger('used')->default(0);

            $table->unique(['actor_key', 'period', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_api_quota_usage');
        Schema::dropIfExists('core_api_idempotency_keys');
        Schema::dropIfExists('core_api_audit_logs');
    }
};
