<?php

declare(strict_types=1);

use App\Support\Registry\MenuRegistry;
use Illuminate\Support\Collection;

/*
 * Menü kaydı: modüller çekirdek öğeleri anahtarla değiştirir, kaldırır, altına
 * ekler; grup adı ve kayıt sırası (kanca önceliği) önemsizdir.
 */

function menuItems(string $area = 'panel'): Collection
{
    return collect(app(MenuRegistry::class)->forArea($area, null))->flatMap(fn (array $group) => $group['items']);
}

test('a module changes core items before the core registers them, at any depth', function () {
    // Modül önce çalışır (öncelik 1); çekirdek sonra (öncelik 50).
    hooks()->action('panel.menu.register', function (MenuRegistry $menu): void {
        $menu->addChild('panel', 'yanlis-grup', 'test.parent', ['key' => 'test.module', 'title' => 'Modül sayfası', 'href' => '/m']);
        $menu->child('panel', 'test.child', ['key' => 'test.grandchild', 'title' => 'Torun', 'href' => '/t']);
        $menu->update('panel', 'test', 'test.child', ['title' => 'Yeni ad']);
        $menu->removeChild('panel', 'test', 'test.parent', 'test.gone');
        $menu->remove('panel', 'test', 'test.hidden');
    }, 1);

    hooks()->action('panel.menu.register', function (MenuRegistry $menu): void {
        $menu->group('panel', 'test', 'Test');
        $menu->add('panel', 'test', ['key' => 'test.parent', 'title' => 'Üst', 'items' => [
            ['key' => 'test.child', 'title' => 'Alt', 'href' => '/a', 'order' => 1],
            ['key' => 'test.gone', 'title' => 'Gidecek', 'href' => '/g', 'order' => 2],
        ]]);
        $menu->add('panel', 'test', ['key' => 'test.hidden', 'title' => 'Gizli', 'href' => '/h']);
    }, 50);

    $items = menuItems();
    $parent = $items->firstWhere('key', 'test.parent');
    $children = collect($parent['items']);

    expect($items->pluck('key'))->not->toContain('test.hidden')
        ->and($children->pluck('key')->all())->toBe(['test.child', 'test.module'])
        ->and($children->firstWhere('key', 'test.child')['title'])->toBe('Yeni ad')
        ->and(collect($children->firstWhere('key', 'test.child')['items'])->pluck('key')->all())->toBe(['test.grandchild']);
});

test('a child with an existing key replaces it, and a missing parent is ignored', function () {
    hooks()->action('panel.menu.register', function (MenuRegistry $menu): void {
        $menu->group('panel', 'test', 'Test');
        $menu->add('panel', 'test', ['key' => 'test.parent', 'title' => 'Üst', 'items' => [
            ['key' => 'test.child', 'title' => 'Eski', 'href' => '/a'],
        ]]);
        $menu->child('panel', 'test.parent', ['key' => 'test.child', 'title' => 'Yeni', 'href' => '/b']);
        $menu->child('panel', 'test.yok', ['key' => 'test.orphan', 'title' => 'Sahipsiz', 'href' => '/o']);
    });

    $children = collect(menuItems()->firstWhere('key', 'test.parent')['items']);

    expect($children)->toHaveCount(1)
        ->and($children->first()['title'])->toBe('Yeni')
        ->and(json_encode(menuItems()))->not->toContain('test.orphan');
});

test('a hidden section stays in the navigation for its inner menu but out of the sidebar', function () {
    hooks()->action('panel.menu.register', function (MenuRegistry $menu): void {
        $menu->group('panel', 'test', 'Test');
        $menu->add('panel', 'test', ['key' => 'test.profile', 'title' => 'Profil', 'href' => '/p', 'sidebar' => false, 'items' => [
            ['key' => 'test.profile.edit', 'title' => 'Bilgilerim', 'href' => '/p'],
        ]]);
        $menu->add('panel', 'test', ['key' => 'test.visible', 'title' => 'Görünür', 'href' => '/v']);
    });

    $items = menuItems();

    expect($items->firstWhere('key', 'test.profile')['sidebar'])->toBeFalse()
        ->and($items->firstWhere('key', 'test.profile')['items'][0]['key'])->toBe('test.profile.edit')
        ->and($items->firstWhere('key', 'test.visible')['sidebar'])->toBeTrue();
});
