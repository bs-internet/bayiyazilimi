<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kargo Yönetimi › Bayi Grubu Kuralları ve Bayiye Özel Kurallar yetkileri. Kurulu
 * sistemde bayi grubunu düzenleyebilen roller grup kurallarını, bayi ayarlarını
 * değiştirebilen roller bayi kurallarını alır; yeni kurulumda PanelPermissionSeeder kurar.
 */
return new class extends Migration
{
    /** @return array<string, array<string, string>> temel yetki => yeni yetkiler */
    private function permissions(): array
    {
        return [
            'panel.shop.dealer-groups.update' => [
                'panel.shop.shipping.groups.index' => __('Bayi grubu kargo kurallarını listele'),
                'panel.shop.shipping.groups.update' => __('Bayi grubunun kargo kuralını değiştir'),
            ],
            'panel.shop.customers.type' => [
                'panel.shop.shipping.dealers.index' => __('Bayiye özel kargo kurallarını listele'),
                'panel.shop.shipping.dealers.update' => __('Bayinin kargo kuralını değiştir'),
            ],
        ];
    }

    public function up(): void
    {
        foreach ($this->permissions() as $baseName => $permissions) {
            $base = Permission::query()->where('name', $baseName)->where('guard_name', 'web')->first();

            if ($base === null) {
                continue;
            }

            $created = collect($permissions)->map(fn (string $label, string $name) => Permission::query()->firstOrCreate(
                ['name' => $name, 'guard_name' => 'web'],
                ['group' => $base->group, 'label' => $label],
            ))->values()->all();

            Role::query()->whereHas('permissions', fn ($q) => $q->whereKey($base->getKey()))
                ->with('permissions')
                ->get()
                ->each(fn (Role $role) => $role->givePermissionTo($created));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', collect($this->permissions())->flatMap(fn (array $p) => array_keys($p))->all())->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
