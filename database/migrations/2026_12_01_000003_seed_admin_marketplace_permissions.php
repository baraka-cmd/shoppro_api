<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSIONS = [
        ['admin.sellers.view', 'Voir les vendeurs', 'sellers', 'read'],
        ['admin.sellers.update', 'Modifier les boutiques', 'sellers', 'update'],
        ['admin.sellers.suspend', 'Suspendre une boutique', 'sellers', 'suspend'],
        ['admin.sellers.activate', 'Activer une boutique', 'sellers', 'activate'],
        ['admin.sellers.feature', 'Mettre une boutique en avant', 'sellers', 'feature'],
        ['admin.sellers.finance', 'Consulter les finances vendeur', 'sellers', 'finance'],
        ['admin.sellers.history', 'Consulter l’historique vendeur', 'sellers', 'history'],
        ['admin.kyc.view', 'Consulter les dossiers KYC', 'kyc', 'read'],
        ['admin.kyc.review', 'Examiner les dossiers KYC', 'kyc', 'review'],
        ['admin.kyc.approve', 'Valider les dossiers KYC', 'kyc', 'approve'],
        ['admin.kyc.reject', 'Refuser les dossiers KYC', 'kyc', 'reject'],
        ['admin.kyc.view_sensitive', 'Consulter les données KYC sensibles', 'kyc', 'view_sensitive'],
        ['admin.users.view', 'Consulter les utilisateurs', 'users', 'read'],
        ['admin.users.create', 'Créer des utilisateurs', 'users', 'create'],
        ['admin.users.update', 'Modifier les utilisateurs', 'users', 'update'],
        ['admin.users.suspend', 'Suspendre les utilisateurs', 'users', 'suspend'],
        ['admin.users.ban', 'Bannir les utilisateurs', 'users', 'ban'],
        ['admin.users.restore', 'Restaurer les utilisateurs', 'users', 'restore'],
        ['admin.users.manage_roles', 'Gérer les rôles utilisateurs', 'users', 'manage_roles'],
        ['admin.users.manage_permissions', 'Gérer les permissions du personnel', 'users', 'manage_permissions'],
        ['admin.audit.view', 'Consulter les audits administratifs', 'audit', 'read'],
    ];

    public function up(): void
    {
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

        DB::table('roles')->updateOrInsert(
            ['name' => 'admin_staff'],
            [
                'display_name' => 'Personnel administratif',
                'description' => 'Accès limité aux modules accordés par permission.',
                'level' => 80,
                'is_active' => true,
                'is_system' => true,
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );

        $adminRoleId = DB::table('roles')->where('name', 'admin')->value('id');
        if ($adminRoleId) {
            $permissionIds = DB::table('permissions')
                ->whereIn('name', array_column(self::PERMISSIONS, 0))
                ->pluck('id');

            foreach ($permissionIds as $permissionId) {
                DB::table('permission_role')->updateOrInsert(
                    ['role_id' => $adminRoleId, 'permission_id' => $permissionId],
                    ['created_at' => $now, 'updated_at' => $now]
                );
            }
        }
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')
            ->whereIn('name', array_column(self::PERMISSIONS, 0))
            ->pluck('id');

        DB::table('permission_role')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        $staffRoleId = DB::table('roles')->where('name', 'admin_staff')->value('id');
        if ($staffRoleId && !DB::table('role_user')->where('role_id', $staffRoleId)->exists()) {
            DB::table('permission_role')->where('role_id', $staffRoleId)->delete();
            DB::table('roles')->where('id', $staffRoleId)->delete();
        }
    }
};
