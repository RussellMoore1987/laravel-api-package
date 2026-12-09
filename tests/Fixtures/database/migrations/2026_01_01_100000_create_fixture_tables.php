<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->unsignedBigInteger('permission_group_id')->nullable();
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email', 255)->nullable()->unique();
            $table->string('status', 20)->default('active');
            $table->char('state', 2)->nullable();
            $table->string('customer_type', 20)->nullable();
            $table->boolean('active')->default(true);
            $table->decimal('lifetime_value', 12, 2)->default(0);
            $table->unsignedInteger('orders_count')->default(0);
            $table->integer('internal_score')->nullable();
            $table->unsignedBigInteger('assigned_user_id')->nullable();
            $table->text('notes')->nullable();
            $table->string('password')->nullable();
            $table->boolean('is_admin')->default(false);
            $table->dateTime('last_order_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('line1');
            $table->string('city', 100);
            $table->char('state', 2)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->decimal('total', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('sku', 50)->unique();
            $table->decimal('price', 10, 2)->default(0);
            $table->unsignedInteger('quantity')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('price', 10, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);
        });

        Schema::create('product_tag', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('tags')->cascadeOnDelete();
        });

        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type', 20)->default('store');
            $table->enum('size', ['small', 'large'])->nullable();
            $table->boolean('active')->default(true);
        });

        Schema::create('internal_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('message');
        });
    }

    public function down(): void
    {
        foreach (['internal_logs', 'locations', 'product_tag', 'tags', 'order_items', 'products', 'orders', 'addresses', 'customers', 'test_users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
