<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('support_tickets', 'attachment')) {
            Schema::table('support_tickets', function (Blueprint $table) {
                $table->string('attachment', 255)->nullable();
            });
        }

        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table('support_tickets', function (Blueprint $table) {
                $table->string('category', 50)->default('other')->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('support_tickets', 'attachment')) {
            Schema::table('support_tickets', function (Blueprint $table) {
                $table->dropColumn('attachment');
            });
        }
    }
};