<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_api_permission_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->text('description')->nullable();
            $table->json('rules')->nullable();
            $table->timestamps();
        });

        Schema::create('core_api_clients', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->foreignId('permission_group_id')->nullable()->constrained('core_api_permission_groups')->nullOnDelete();
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_api_clients');
        Schema::dropIfExists('core_api_permission_groups');
    }
};
