<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_shipments', function (Blueprint $table) {
            $table->foreignId('delivery_driver_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->decimal('gps_latitude', 10, 7)->nullable();
            $table->decimal('gps_longitude', 10, 7)->nullable();
            $table->decimal('gps_accuracy_meters', 8, 2)->nullable();
            $table->timestamp('gps_captured_at')->nullable();
            $table->timestamp('gps_received_at')->nullable();
            $table->string('gps_source', 40)->nullable();

            $table->index(
                ['delivery_driver_id', 'status'],
                'idx_order_shipments_driver_status',
            );
        });
    }

    public function down(): void
    {
        Schema::table('order_shipments', function (Blueprint $table) {
            $table->dropIndex('idx_order_shipments_driver_status');
            $table->dropConstrainedForeignId('delivery_driver_id');
            $table->dropColumn([
                'gps_latitude',
                'gps_longitude',
                'gps_accuracy_meters',
                'gps_captured_at',
                'gps_received_at',
                'gps_source',
            ]);
        });
    }
};
