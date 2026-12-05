<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSIONS = [
        ['admin.products.view', 'Consulter le catalogue produits', 'products', 'read'],
        ['admin.products.manage', 'Gérer les produits', 'products', 'manage'],
        ['admin.catalog.view', 'Consulter catégories et marques', 'catalog', 'read'],
        ['admin.catalog.manage', 'Gérer catégories et marques', 'catalog', 'manage'],
        ['admin.orders.view', 'Consulter les commandes marketplace', 'orders', 'read'],
        ['admin.orders.manage', 'Gérer les commandes marketplace', 'orders', 'manage'],
        ['admin.stocks.view', 'Consulter les stocks marketplace', 'stocks', 'read'],
        ['admin.stocks.adjust', 'Ajuster les stocks marketplace', 'stocks', 'adjust'],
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
    }
};
