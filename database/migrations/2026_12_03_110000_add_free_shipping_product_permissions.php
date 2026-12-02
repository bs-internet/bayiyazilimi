<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * Kargo Yönetimi › Ücretsiz Kargolu Ürünler yetkileri. Kurulu sistemde kargo
 * ayarlarını güncelleyebilen roller bunları da alır; yeni kurulumda
 * PanelPermissionSeeder kurar.
 */
return new class extends Migration
{
    private const BASE = 'panel.shop.shipping-settings.update';

    /** @return array<string, string> */
    private function permissions(): array
    {
        return [
            'panel.shop.shipping.free-products.index' => __('Ücretsiz kargolu ürünleri listele'),
            'panel.shop.shipping.free-products.store' => __('Ürünü ücretsiz kargolu yap'),
            'panel.shop.shipping.free-products.destroy' => __('Ürünün ücretsiz kargosunu kaldır'),
        ];
    }

    public function up(): void
    {
        $base = Permission::query()->where('name', self::BASE)->where('guard_name', 'web')->first();

        if ($base === null) {
            return;
        }

        $created = collect($this->permissions())->map(fn (string $label, string $name) => Permission::query()->firstOrCreate(
            ['name' => $name, 'guard_name' => 'web'],
            ['group' => $base->group, 'label' => $label],
        ))->values()->all();

        Role::query()->whereHas('permissions', fn ($q) => $q->whereKey($base->getKey()))
            ->with('permissions')
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($created));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', array_keys($this->permissions()))->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
