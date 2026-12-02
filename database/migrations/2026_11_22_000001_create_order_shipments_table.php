<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->enum('fulfillment_type', ['shoppro', 'seller']);
            $table->foreignId('seller_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('shipping_method', 100)->nullable();
            $table->decimal('shipping_fee', 12, 2)->default(0);
            $table->string('status', 32)->default('pending');
            $table->string('carrier', 100)->nullable();
            $table->string('tracking_number', 100)->nullable();
            $table->string('tracking_url', 500)->nullable();
            $table->timestamp('estimated_delivery_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'seller_id'], 'idx_order_shipments_order_seller');
            $table->index('tracking_number', 'idx_order_shipments_tracking');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('order_shipment_id')
                ->nullable()
                ->after('seller_id')
                ->constrained('order_shipments')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_shipment_id');
        });

        Schema::dropIfExists('order_shipments');
    }
};
