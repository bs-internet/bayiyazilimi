import { usePage } from '@inertiajs/react';
import { resolveNavIcon } from '@/lib/navigation-icons';
import { toUrl } from '@/lib/utils';
import type { NavItem } from '@/types';

/** Menü ağacında anahtarı verilen öğeyi bulur (her derinlikte). */
function findItem(items: NavItem[], key: string): NavItem | null {
    for (const item of items) {
        if (item.key === key) {
            return item;
        }

        const found = findItem(item.items ?? [], key);

        if (found) {
            return found;
        }
    }

    return null;
}

/**
 * Bölüm (iç) menüsü: sidebar'daki `menuKey` öğesinin alt öğelerinden kurulur
 * (MenuRegistry; yetkiye göre süzülmüş). Böylece modüllerin `addChild()` /
 * `child()` ile eklediği sayfalar iç menüde de görünür. Alt öğesi olmayan
 * bölüm (tek sayfa) kendisini gösterir. Menü kaydı yoksa `fallback` kullanılır.
 */
export function useSectionItems(
    menuKey: string,
    fallback: NavItem[] = [],
    sort?: (a: NavItem, b: NavItem) => number,
    options: { icons?: boolean } = {},
): NavItem[] {
    const { navigation } = usePage().props;
    const parent = findItem(
        (navigation ?? []).flatMap((group) => group.items),
        menuKey,
    );

    const source = parent?.items?.length
        ? parent.items
        : parent && toUrl(parent.href) !== '#'
          ? [parent]
          : null;

    const items = source
        ? source.map((item) => ({
              key: item.key,
              title: item.title,
              // Menü adresleri mutlak gelir; etkin öğe eşleşmesi yol üzerinden yapılır.
              href: toUrl(item.href).replace(/^https?:\/\/[^/]+/, ''),
              icon: options.icons ? resolveNavIcon(item.icon) : null,
          }))
        : fallback;

    return sort ? [...items].sort(sort) : items;
}
