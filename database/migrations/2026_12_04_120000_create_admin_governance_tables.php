<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        ['admin.reports.view', 'Consulter les rapports', 'reports', 'read'],
        ['admin.reports.financial', 'Consulter les rapports financiers', 'reports', 'financial'],
        ['admin.reports.export', 'Exporter les rapports', 'reports', 'export'],
        ['admin.settings.view', 'Consulter les paramètres', 'settings', 'read'],
        ['admin.settings.update', 'Modifier les paramètres', 'settings', 'update'],
        ['admin.audit.export', 'Exporter les journaux d’audit', 'audit', 'export'],
        ['admin.legal.manage', 'Modifier les documents légaux', 'legal', 'manage'],
        ['admin.legal.approve', 'Valider les documents légaux', 'legal', 'approve'],
        ['admin.legal.publish', 'Publier les documents légaux', 'legal', 'publish'],
        ['admin.faq.manage', 'Gérer les FAQ', 'faq', 'manage'],
        ['admin.faq.publish', 'Publier les FAQ', 'faq', 'publish'],
    ];

    public function up(): void
    {
        Schema::create('setting_history', function (Blueprint $table) {
            $table->id();
            $table->string('setting_key', 100);
            $table->text('old_value')->nullable();
            $table->text('new_value');
            $table->timestamp('effective_at')->nullable();
            $table->string('status', 20)->default('applied');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['setting_key', 'effective_at']);
        });

        Schema::create('security_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 100);
            $table->string('severity', 20)->default('warning');
            $table->string('description', 500);
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('url', 255)->nullable();
            $table->string('method', 10)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['event_type', 'created_at']);
            $table->index(['severity', 'created_at']);
        });

        Schema::create('legal_document_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legal_document_id')->constrained('legal_documents')->cascadeOnDelete();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 255);
            $table->string('slug', 280);
            $table->string('type', 40);
            $table->longText('content');
            $table->string('version', 20);
            $table->timestamp('published_at')->nullable();
            $table->boolean('is_active')->default(false);
            $table->string('status', 20)->default('draft');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['legal_document_id', 'created_at']);
        });

        Schema::create('legal_document_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('legal_document_id')->constrained('legal_documents')->cascadeOnDelete();
            $table->string('version', 20);
            $table->string('context', 80)->nullable();
            $table->timestamp('accepted_at')->useCurrent();
            $table->unique(['user_id', 'legal_document_id', 'version'], 'legal_acceptance_unique');
            $table->index(['legal_document_id', 'version']);
        });

        if (Schema::hasTable('faqs') && !Schema::hasColumn('faqs', 'audience')) {
            Schema::table('faqs', function (Blueprint $table) {
                $table->string('audience', 20)->default('all')->index();
            });
        }

        if (Schema::hasTable('legal_documents') && !Schema::hasColumn('legal_documents', 'status')) {
            Schema::table('legal_documents', function (Blueprint $table) {
                $table->string('status', 20)->default('draft')->index();
            });
            DB::table('legal_documents')
                ->where('is_active', true)
                ->whereNotNull('published_at')
                ->where('published_at', '<=', now())
                ->update(['status' => 'published']);
            DB::table('legal_documents')
                ->where('is_active', true)
                ->whereNotNull('published_at')
                ->where('published_at', '>', now())
                ->update(['status' => 'scheduled']);
        }

        $now = now();
        foreach (self::PERMISSIONS as [$name, $displayName, $group, $action]) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                [
                    'display_name' => $displayName,
                    'description' => null,
                    'group' => $group,
                    'action' => $action,
                    'is_active' => true,
                    'is_system' => true,
                    'updated_at' => $now,
                    'created_at' => $now,
                ]
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_document_acceptances');
        Schema::dropIfExists('legal_document_versions');
        Schema::dropIfExists('security_events');
        Schema::dropIfExists('setting_history');

        if (Schema::hasTable('faqs') && Schema::hasColumn('faqs', 'audience')) {
            Schema::table('faqs', function (Blueprint $table) {
                $table->dropColumn('audience');
            });
        }

        if (Schema::hasTable('legal_documents') && Schema::hasColumn('legal_documents', 'status')) {
            Schema::table('legal_documents', function (Blueprint $table) {
                $table->dropColumn('status');
            });
        }

        $permissionNames = array_column(self::PERMISSIONS, 0);
        $permissionIds = DB::table('permissions')->whereIn('name', $permissionNames)->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('name', $permissionNames)->delete();
    }
};
