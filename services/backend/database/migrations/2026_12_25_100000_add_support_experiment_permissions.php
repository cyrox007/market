<?php

use Illuminate\Database\Migrations\Migration;
use App\Models\SupportClassifierState;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    private const PERMISSIONS=['train support_experiments','switch support_experiments'];
    public function up(): void
    {
        foreach (self::PERMISSIONS as $name) { Permission::findOrCreate($name,'web'); }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void
    {
        SupportClassifierState::whereKey(3)->delete();
        Permission::whereIn('name',self::PERMISSIONS)->where('guard_name','web')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
