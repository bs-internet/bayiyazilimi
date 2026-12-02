<?php

declare(strict_types=1);

namespace App\Support\Registry;

use App\Enums\UserType;
use App\Models\User;

/**
 * Sidebar menüsünün tipli builder'ı. Çekirdek ve modüller, ilgili alanın
 * (`panel` / `app`) `{area}.menu.register` hook'una bağlanıp buraya yazar.
 *
 * Menü, her istekte kullanıcıya göre yeniden kurulur: yetki kontrolünden geçen
 * öğeler `order`'a göre sıralanır, boş gruplar gizlenir. Sonuç `navigation`
 * paylaşılan prop'u olarak Inertia ile paylaşılır.
 */
final class MenuRegistry
{
    /**
     * @var array<string, bool>
     */
    private array $registeredAreas = [];

    /**
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $groups = [];

    /**
     * Var olan öğelerin altına eklenenler: alan → üst öğe anahtarı → öğeler.
     * Menü kurulurken uygulanır; kayıt sırası önemsizdir.
     *
     * @var array<string, array<string, array<string, array<string, mixed>>>>
     */
    private array $children = [];

    /**
     * Öğelere sonradan uygulanan alan değişiklikleri: alan → öğe anahtarı → alanlar.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $updates = [];

    /**
     * Kaldırılan öğeler: alan → öğe anahtarı → (üst öğe anahtarı ya da '*' = her yerde).
     *
     * @var array<string, array<string, list<string>>>
     */
    private array $removed = [];

    public function group(string $area, string $key, string $label, int $order = 100): self
    {
        $this->groups[$area][$key] ??= [
            'key' => $key,
            'label' => $label,
            'order' => $order,
            'items' => [],
        ];

        // Var olan grubun etiketi/sırası güncellenebilsin.
        $this->groups[$area][$key]['label'] = $label;
        $this->groups[$area][$key]['order'] = $order;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    public function add(string $area, string $group, array $item): self
    {
        if (! isset($item['key'])) {
            throw new \InvalidArgumentException(__('Menu item key is required.'));
        }

        $this->groups[$area][$group] ??= [
            'key' => $group,
            'label' => ucfirst($group),
            'order' => 100,
            'items' => [],
        ];

        $this->groups[$area][$group]['items'][(string) $item['key']] = [
            'order' => 100,
            'permission' => null,
            'icon' => null,
            'href' => '#',
            'items' => [],
            ...$item,
        ];

        return $this;
    }

    /**
     * Var olan bir öğenin alanlarını değiştirir (ör. modülün çekirdek öğenin
     * adını, sırasını ya da adresini değiştirmesi). Öğe anahtarla, hangi grupta
     * ve derinlikte olursa olsun bulunur; kayıt sırası önemsizdir (öncelik
     * vermek gerekmez). `$group` geriye uyum için durur, aramada kullanılmaz.
     * Öğe yoksa etkisizdir.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(string $area, string $group, string $key, array $attributes): self
    {
        unset($attributes['key'], $attributes['items']);
        $this->updates[$area][$key] = [...($this->updates[$area][$key] ?? []), ...$attributes];

        return $this;
    }

    /**
     * Bir öğeyi (alt öğeleriyle) kaldırır (modül, çekirdeğin bir öğesini
     * gizlemek istediğinde). Anahtarla, her derinlikte; kayıt sırası önemsizdir.
     */
    public function remove(string $area, string $group, string $key): self
    {
        $this->removed[$area][$key][] = '*';

        return $this;
    }

    /**
     * Var olan bir öğenin alt menüsüne öğe ekler (aynı anahtarlı alt öğe
     * varsa yerine geçer). Üst öğe anahtarla, hangi grupta ve derinlikte olursa
     * olsun bulunur; kayıt sırası önemsizdir. Üst öğe hiç yoksa etkisizdir.
     *
     * @param  array<string, mixed>  $item
     */
    public function addChild(string $area, string $group, string $parentKey, array $item): self
    {
        return $this->child($area, $parentKey, $item);
    }

    /**
     * Grup adı istemeyen kısa yol: `child('panel', 'panel.tools.definitions', [...])`.
     *
     * @param  array<string, mixed>  $item
     */
    public function child(string $area, string $parentKey, array $item): self
    {
        if (! isset($item['key'])) {
            throw new \InvalidArgumentException(__('Menu item key is required.'));
        }

        $this->children[$area][$parentKey][(string) $item['key']] = ['order' => 100, 'permission' => null, 'href' => '#', ...$item];

        return $this;
    }

    /**
     * Bir öğenin alt menüsünden öğe kaldırır. Öğe yoksa etkisizdir.
     */
    public function removeChild(string $area, string $group, string $parentKey, string $key): self
    {
        $this->removed[$area][$key][] = $parentKey;

        return $this;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forUser(?User $user): array
    {
        $area = $this->areaForUser($user);

        if ($area === null) {
            return [];
        }

        return $this->forArea($area, $user);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forArea(string $area, ?User $user): array
    {
        $this->registerArea($area);

        return collect($this->groups[$area] ?? [])
            ->sortBy('order')
            ->map(function (array $group) use ($user, $area): array {
                $group['items'] = collect($group['items'] ?? [])
                    ->map(fn (array $item): ?array => ($prepared = $this->prepare($item, $area, null)) === null ? null : $this->buildAuthorizedItem($prepared, $user))
                    ->filter()
                    ->sortBy('order')
                    ->values()
                    ->all();

                return $group;
            })
            ->filter(fn (array $group): bool => count($group['items']) > 0)
            ->values()
            ->all();
    }

    /**
     * Öğeye sonradan gelen değişiklikleri uygular: kaldırma, alan değişikliği,
     * modüllerin eklediği alt öğeler (aynı anahtarlı alt öğe yerine geçer).
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function prepare(array $item, string $area, ?string $parentKey): ?array
    {
        $key = (string) $item['key'];
        $removed = $this->removed[$area][$key] ?? [];

        if (in_array('*', $removed, true) || ($parentKey !== null && in_array($parentKey, $removed, true))) {
            return null;
        }

        $item = [...$item, ...($this->updates[$area][$key] ?? [])];

        $children = [];
        foreach ([...array_values($item['items'] ?? []), ...array_values($this->children[$area][$key] ?? [])] as $child) {
            $children[(string) $child['key']] = $child;
        }

        $item['items'] = array_values(array_filter(array_map(
            fn (array $child): ?array => $this->prepare($child, $area, $key),
            array_values($children),
        )));

        return $item;
    }

    private function registerArea(string $area): void
    {
        if (($this->registeredAreas[$area] ?? false) === true) {
            return;
        }

        $this->registeredAreas[$area] = true;

        hooks()->do("{$area}.menu.register", $this);
    }

    private function areaForUser(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        return $user->user_type === UserType::Admin ? 'panel' : 'app';
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function buildAuthorizedItem(array $item, ?User $user): ?array
    {
        $children = collect($item['items'] ?? [])
            ->map(fn (array $child): ?array => $this->buildAuthorizedItem($child, $user))
            ->filter()
            ->sortBy('order')
            ->values()
            ->all();

        $permission = $item['permission'] ?? null;
        $isAuthorized = $permission === null || $permission === '' || $user?->can($permission) === true;

        // Yetkisiz ve görünür alt öğesi olmayan dal gizlenir.
        if (! $isAuthorized && count($children) === 0) {
            return null;
        }

        // Kendi sayfası olmayan grup (href '#', ör. Sistem Araçları) alt öğesi kalmayınca gizlenir.
        if (($item['href'] ?? '#') === '#' && ($item['items'] ?? []) !== [] && count($children) === 0) {
            return null;
        }

        return [
            'key' => $item['key'],
            'title' => $item['title'],
            'href' => $item['href'] ?? '#',
            'icon' => $item['icon'] ?? null,
            // Bölüm giriş sayfasındaki kartın açıklaması (isteğe bağlı).
            'description' => $item['description'] ?? null,
            'permission' => $permission,
            'order' => $item['order'] ?? 100,
            'items' => $children,
            // false: alt öğeler sidebar'da açılır menü olarak gösterilmez, öğe düz bağlantıdır.
            'collapsible' => $item['collapsible'] ?? true,
            // false: öğe sidebar'da hiç görünmez; yalnız bölüm (iç) menüsünün kaynağıdır
            // (ör. Profil bölümü, kullanıcı menüsünden açılan Hesabım).
            'sidebar' => ($item['sidebar'] ?? true) !== false,
        ];
    }
}
