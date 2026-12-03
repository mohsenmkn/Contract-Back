<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration {
    public function up(): void
    {
        $permission = Permission::query()->where('name', 'contracts.create')->where('guard_name', 'web')->first();
        if (!$permission) return;
        Role::query()->whereIn('name', ['unit_head', 'unit_contract_staff', 'unit_manager', 'unit_deputy'])
            ->where('guard_name', 'web')->get()->each(fn (Role $role) => $role->revokePermissionTo($permission));
    }

    public function down(): void
    {
        $permission = Permission::query()->where('name', 'contracts.create')->where('guard_name', 'web')->first();
        if (!$permission) return;
        Role::query()->whereIn('name', ['unit_head', 'unit_contract_staff', 'unit_manager', 'unit_deputy'])
            ->where('guard_name', 'web')->get()->each(fn (Role $role) => $role->givePermissionTo($permission));
    }
};
