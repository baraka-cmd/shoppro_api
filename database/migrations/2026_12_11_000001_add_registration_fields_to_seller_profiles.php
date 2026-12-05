<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seller_profiles', function (Blueprint $table) {
            $table->string('shop_category', 50)->nullable()->after('shop_slug');
            $table->string('seller_type', 20)->nullable()->after('shop_category');
            $table->timestamp('terms_accepted_at')->nullable();
            $table->timestamp('seller_terms_accepted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('seller_profiles', function (Blueprint $table) {
            $table->dropColumn([
                'shop_category',
                'seller_type',
                'terms_accepted_at',
                'seller_terms_accepted_at',
            ]);
        });
    }
};
