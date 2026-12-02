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
        if (!Schema::hasTable('faq_categories')) {
            Schema::create('faq_categories', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('slug', 180)->unique();
                $table->string('icon', 100)->nullable();
                $table->text('description')->nullable();
                $table->integer('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->softDeletes();
                $table->index('is_active');
                $table->index('sort_order');
            });
        }

        if (!Schema::hasColumn('faqs', 'faq_category_id')) {
            Schema::table('faqs', function (Blueprint $table) {
                $table->foreignId('faq_category_id')
                    ->nullable()
                    ->constrained('faq_categories')
                    ->nullOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('faqs', 'faq_category_id')) {
            Schema::table('faqs', function (Blueprint $table) {
                $table->dropForeign(['faq_category_id']);
                $table->dropColumn('faq_category_id');
            });
        }

        Schema::dropIfExists('faq_categories');
    }
};