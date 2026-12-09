<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_api_token_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('token_id')->unique();
            $table->json('restrictions')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('rotated_from_token_id')->nullable();
            $table->timestamp('expiry_notified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_api_token_settings');
    }
};
