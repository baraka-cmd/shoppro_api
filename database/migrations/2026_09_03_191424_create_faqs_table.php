<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('faqs', 'slug')) {
            Schema::table('faqs', function (Blueprint $table) {
                $table->string('slug', 550)->nullable()->unique();
            });
        }

        if (!Schema::hasColumn('faqs', 'is_popular')) {
            Schema::table('faqs', function (Blueprint $table) {
                $table->boolean('is_popular')->default(false);
            });
        }

        if (!Schema::hasColumn('faqs', 'sort_order')) {
            Schema::table('faqs', function (Blueprint $table) {
                $table->integer('sort_order')->default(0);
            });
        }

        foreach (DB::table('faqs')->whereNull('slug')->get(['id', 'question']) as $faq) {
            $baseSlug = Str::slug($faq->question) ?: 'faq';
            $slug = $baseSlug;
            if (DB::table('faqs')->where('slug', $slug)->exists()) {
                $slug .= '-' . $faq->id;
            }

            DB::table('faqs')
                ->where('id', $faq->id)
                ->update(['slug' => $slug]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('faqs', function (Blueprint $table) {
            $table->dropUnique('faqs_slug_unique');
            $table->dropColumn(['slug', 'is_popular', 'sort_order']);
        });
    }
};