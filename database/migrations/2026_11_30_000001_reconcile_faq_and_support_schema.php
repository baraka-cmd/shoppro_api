<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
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

        if (Schema::hasTable('faqs')) {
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

            if (!Schema::hasColumn('faqs', 'faq_category_id')) {
                Schema::table('faqs', function (Blueprint $table) {
                    $table->foreignId('faq_category_id')
                        ->nullable()
                        ->constrained('faq_categories')
                        ->nullOnDelete();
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

        if (Schema::hasTable('support_tickets')) {
            if (!Schema::hasColumn('support_tickets', 'attachment')) {
                Schema::table('support_tickets', function (Blueprint $table) {
                    $table->string('attachment', 255)->nullable();
                });
            }

            if (Schema::hasColumn('support_tickets', 'category')
                && Schema::getConnection()->getDriverName() !== 'sqlite') {
                Schema::table('support_tickets', function (Blueprint $table) {
                    $table->string('category', 50)->default('other')->change();
                });
            }
        }

        if (Schema::hasTable('ticket_messages')
            && !Schema::hasColumn('ticket_messages', 'deleted_at')) {
            Schema::table('ticket_messages', function (Blueprint $table) {
                $table->softDeletes();
            });
        }
    }

    public function down(): void
    {
        // Keep reconciled columns: they may have existed before this migration ran.
    }
};
