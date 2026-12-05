<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legal_document_versions', function (Blueprint $table) {
            $table->foreignId('reviewed_by')->nullable()
                ->after('changed_by')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('published_at');
        });
        DB::table('permissions')->updateOrInsert(
            ['name' => 'admin.legal.approve'],
            [
                'display_name' => 'Valider les documents légaux',
                'description' => 'Approuver une version légale soumise à révision.',
                'group' => 'legal',
                'action' => 'approve',
                'is_active' => true,
                'is_system' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        Schema::table('legal_document_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn('reviewed_at');
        });
        $permissionIds = DB::table('permissions')
            ->where('name', 'admin.legal.approve')
            ->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
    }
};
