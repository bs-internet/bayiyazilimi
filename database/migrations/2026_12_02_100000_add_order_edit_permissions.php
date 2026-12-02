<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * Sipariş düzenleme ve bayiye kartla ödeme bağlantısı yetkileri. Kurulu sistemde
 * siparişin ödeme durumunu değiştirebilen roller bunları da alır; yeni kurulumda
 * PanelPermissionSeeder kurar.
 */
return new class extends Migration
{
    private const BASE = 'panel.shop.orders.payment';

    /** @return array<string, string> */
    private function permissions(): array
    {
        return [
            'panel.shop.orders.edit' => __('Sipariş düzenleme ekranı'),
            'panel.shop.orders.products' => __('Sipariş düzenlemede ürün ara'),
            'panel.shop.orders.update' => __('Sipariş içeriğini (ürün, adet, fiyat) düzenle'),
            'panel.shop.orders.payment-link' => __('Bayiye kartla ödeme bağlantısı gönder'),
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
