<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FaqSupportSchemaMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reconciliation_adds_legacy_faq_and_support_fields(): void
    {
        Schema::table('faqs', function (Blueprint $table) {
            $table->dropUnique('faqs_slug_unique');
            $table->dropColumn(['slug', 'is_popular', 'sort_order']);
        });
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->dropColumn('attachment');
        });
        Schema::table('ticket_messages', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });

        DB::table('faqs')->insert([
            'question' => 'Comment suivre ma commande ?',
            'answer' => 'Consultez le détail de votre commande.',
            'category' => 'orders',
            'views_count' => 0,
            'helpful_count' => 0,
            'position' => 0,
            'is_active' => true,
            'is_featured' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path(
            'migrations/2026_11_30_000001_reconcile_faq_and_support_schema.php',
        );
        $migration->up();

        $this->assertTrue(Schema::hasColumn('faqs', 'slug'));
        $this->assertTrue(Schema::hasColumn('faqs', 'is_popular'));
        $this->assertTrue(Schema::hasColumn('faqs', 'sort_order'));
        $this->assertTrue(Schema::hasColumn('support_tickets', 'attachment'));
        $this->assertTrue(Schema::hasColumn('ticket_messages', 'deleted_at'));
        $this->assertSame(
            'comment-suivre-ma-commande',
            DB::table('faqs')->value('slug'),
        );
    }
}
