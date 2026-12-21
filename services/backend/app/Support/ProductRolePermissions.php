<?php

namespace App\Support;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Дополнительные права штатных менеджеров и редакторов контента. */
final class ProductRolePermissions
{
    public static function apply(): void
    {
        $privateLinks = Permission::findOrCreate('update private_price_links', 'web');
        $manager = Role::query()->where('guard_name', 'web')->where('name', 'manager')->first();
        $manager?->givePermissionTo($privateLinks);

        $editor = Role::query()->where('guard_name', 'web')->where('name', 'editor')->first();
        $catalog = Permission::query()->where('guard_name', 'web')->whereIn('name', [
            'viewAny products', 'view products', 'create products', 'update products',
            'viewAny categories', 'view categories', 'create categories', 'update categories',
            'viewAny attributes', 'view attributes', 'create attributes', 'update attributes', 'delete attributes',
            'viewAny product_collections', 'view product_collections', 'create product_collections',
            'update product_collections', 'delete product_collections',
        ])->get();
        $editor?->givePermissionTo($catalog);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
