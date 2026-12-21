<?php

namespace App\Support;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Разграничение работы с каталогом и ценами для штатных ролей. */
final class ProductRolePermissions
{
    public const COMMERCIAL = 'update product_commercial';

    public static function apply(): void
    {
        $permission = Permission::findOrCreate(self::COMMERCIAL, 'web');
        $privateLinks = Permission::findOrCreate('update private_price_links', 'web');
        $content = [
            'create products', 'update products',
            'create categories', 'update categories',
            'create attributes', 'update attributes', 'delete attributes',
            'viewAny product_collections', 'view product_collections',
            'create product_collections', 'update product_collections', 'delete product_collections',
            'viewAny catalog_sync',
        ];
        $catalogRead = ['viewAny products', 'view products', 'viewAny categories', 'view categories', 'viewAny attributes', 'view attributes'];
        $roles = Role::query()->where('guard_name', 'web')->get()->keyBy('name');
        // Сохраняем ранее выданные права сторонних ролей на цены.
        foreach ($roles as $role) {
            if ($role->permissions->contains('name', 'update products') || in_array($role->name, ['admin', 'super_admin', 'manager', 'editor'], true)) {
                $role->givePermissionTo($permission);
            }
            if (in_array($role->name, ['manager', 'admin', 'super_admin'], true)) {
                $role->givePermissionTo($privateLinks);
            }
        }
        $manager = $roles->get('manager');
        $editor = $roles->get('editor');
        $existing = Permission::query()->where('guard_name', 'web')->whereIn('name', [...$content, ...$catalogRead])->get();
        if ($manager) {
            foreach ($existing->whereIn('name', $content) as $grant) {
                $manager->revokePermissionTo($grant);
            }
            $manager->givePermissionTo($existing->whereIn('name', $catalogRead));
        }
        if ($editor) {
            $editor->givePermissionTo($existing);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
