import { Head, Link, router } from '@inertiajs/react';
import { PackageCheck, Plus, Search, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import {
    Page,
    PageTitle,
    SectionCard,
    TableCard,
} from '@/components/admin/page';
import { DataPagination } from '@/components/data-pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { Input } from '@/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { t } from '@/lib/i18n';
import { index as shippingIndex } from '@/routes/panel/shop/shipping';
import {
    destroy,
    index,
    store,
} from '@/routes/panel/shop/shipping/free-products';
import type { Paginated } from '@/types';

type Row = { id: string; sku: string; name: string; status: string };

type Props = {
    products: Paginated<Row & { url: string | null }>;
    /** Arama terimi ve sonuçları (henüz ücretsiz kargolu olmayan ürünler). */
    q: string;
    results: Row[];
};

function PassiveBadge({ status }: { status: string }) {
    return status === 'active' ? null : (
        <Badge variant="secondary">{t('Pasif')}</Badge>
    );
}

export default function FreeShippingProducts({ products, q, results }: Props) {
    const [query, setQuery] = useState(q);
    const [loading, setLoading] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);
    const first = useRef(true);

    // Yazdıkça ara (250 ms bekleyerek); yalnız arama sonuçları yeniden yüklenir.
    useEffect(() => {
        if (first.current) {
            first.current = false;

            return;
        }

        const timer = window.setTimeout(() => {
            const term = query.trim();
            router.get(
                index.url({ query: term.length >= 2 ? { q: term } : {} }),
                {},
                {
                    only: ['results', 'q'],
                    preserveState: true,
                    preserveScroll: true,
                    replace: true,
                    onStart: () => setLoading(true),
                    onFinish: () => setLoading(false),
                },
            );
        }, 250);

        return () => window.clearTimeout(timer);
    }, [query]);

    const add = (row: Row) =>
        router.post(
            store.url(),
            { product_id: row.id },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setBusy(row.id),
                onFinish: () => setBusy(null),
            },
        );

    const remove = (row: Row) =>
        router.delete(destroy.url(row.id), {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setBusy(row.id),
            onFinish: () => setBusy(null),
        });

    const searching = query.trim().length >= 2;

    return (
        <>
            <Head title={t('Ücretsiz Kargolu Ürünler')} />

            <Page embedded>
                <PageTitle
                    compact
                    title={t('Ücretsiz Kargolu Ürünler')}
                    description={t(
                        'Bu ürünler kargo ücretine girmez. Sepetteki ürünlerin hepsi ücretsiz kargoluysa kargo ücreti alınmaz.',
                    )}
                />

                <SectionCard
                    title={t('Ürün ekle')}
                    description={t(
                        'Ürün adı, SKU ya da barkodla arayın; "Ekle" ile hemen kaydedilir.',
                    )}
                >
                    <div className="flex flex-col gap-3">
                        <div className="relative">
                            <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder={t(
                                    'Ürün adı veya SKU ile ara (en az 2 karakter)',
                                )}
                                className="pl-8"
                                autoFocus
                            />
                        </div>

                        {searching && (
                            <div className="max-h-80 overflow-y-auto rounded-md border">
                                {loading && results.length === 0 ? (
                                    <p className="p-3 text-sm text-muted-foreground">
                                        {t('Aranıyor…')}
                                    </p>
                                ) : results.length === 0 ? (
                                    <p className="p-3 text-sm text-muted-foreground">
                                        {t(
                                            'Sonuç yok ya da bulunan ürünler zaten ücretsiz kargolu.',
                                        )}
                                    </p>
                                ) : (
                                    results.map((p) => (
                                        <div
                                            key={p.id}
                                            className="flex items-center gap-3 border-b px-3 py-2 text-sm last:border-b-0"
                                        >
                                            <span className="flex-1">
                                                <span className="font-medium">
                                                    {p.name}
                                                </span>{' '}
                                                <PassiveBadge
                                                    status={p.status}
                                                />
                                                <span className="block text-xs text-muted-foreground">
                                                    {p.sku}
                                                </span>
                                            </span>
                                            <Button
                                                type="button"
                                                size="sm"
                                                disabled={busy !== null}
                                                onClick={() => add(p)}
                                            >
                                                <Plus />
                                                {t('Ekle')}
                                            </Button>
                                        </div>
                                    ))
                                )}
                            </div>
                        )}
                    </div>
                </SectionCard>

                {products.data.length === 0 ? (
                    <Empty className="border">
                        <EmptyHeader>
                            <EmptyMedia variant="icon">
                                <PackageCheck />
                            </EmptyMedia>
                            <EmptyTitle>
                                {t('Ücretsiz kargolu ürün yok')}
                            </EmptyTitle>
                            <EmptyDescription>
                                {t(
                                    'Yukarıdan arayıp ekleyebilir ya da ürün düzenleme ekranındaki "Ücretsiz kargo" işaretini kullanabilirsiniz.',
                                )}
                            </EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                ) : (
                    <TableCard
                        footer={
                            <DataPagination
                                paginator={products}
                                label={t('ürün')}
                            />
                        }
                    >
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Ürün')}</TableHead>
                                    <TableHead>{t('SKU')}</TableHead>
                                    <TableHead className="w-0" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {products.data.map((p) => (
                                    <TableRow key={p.id}>
                                        <TableCell>
                                            {p.url ? (
                                                <Link
                                                    href={p.url}
                                                    className="font-medium hover:underline"
                                                >
                                                    {p.name}
                                                </Link>
                                            ) : (
                                                <span className="font-medium">
                                                    {p.name}
                                                </span>
                                            )}{' '}
                                            <PassiveBadge status={p.status} />
                                        </TableCell>
                                        <TableCell className="text-muted-foreground">
                                            {p.sku}
                                        </TableCell>
                                        <TableCell>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                disabled={busy !== null}
                                                onClick={() => remove(p)}
                                            >
                                                <X />
                                                {t('Çıkar')}
                                            </Button>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </TableCard>
                )}
            </Page>
        </>
    );
}

FreeShippingProducts.layout = {
    breadcrumbs: [
        { title: t('Kargo Yönetimi'), href: shippingIndex() },
        { title: t('Ücretsiz Kargolu Ürünler'), href: index() },
    ],
};
