import { Head, Link, router } from '@inertiajs/react';
import { Pencil, Plus, Search, Store, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';

import {
    Page,
    PageTitle,
    SectionCard,
    TableCard,
} from '@/components/admin/page';
import { DataPagination } from '@/components/data-pagination';
import { ShippingRuleDialog } from '@/components/shop/shipping-rule-dialog';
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
import { index, update } from '@/routes/panel/shop/shipping/dealers';
import type { Option, Paginated, ShippingTermsValues } from '@/types';

type Dealer = {
    id: string;
    code: string;
    title: string;
    group: string | null;
    /** Bayiye özel kuralın özeti (null = gruptan). */
    rule: string | null;
    shipping: ShippingTermsValues;
    url: string | null;
};

type Props = {
    dealers: Paginated<Dealer>;
    /** Arama terimi ve sonuçları (kuralı olsun olmasın bütün bayiler). */
    q: string;
    results: Dealer[];
    general: string;
    shippingOptions: Option<string>[];
};

function DealerName({ dealer }: { dealer: Dealer }) {
    return (
        <span>
            {dealer.url ? (
                <Link href={dealer.url} className="font-medium hover:underline">
                    {dealer.title}
                </Link>
            ) : (
                <span className="font-medium">{dealer.title}</span>
            )}
            <span className="block text-xs text-muted-foreground">
                {dealer.code}
                {dealer.group ? ` · ${dealer.group}` : ''}
            </span>
        </span>
    );
}

export default function ShippingDealers({
    dealers,
    q,
    results,
    general,
    shippingOptions,
}: Props) {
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

    // Kuralı kaldır: iki alan da boş = gruptan.
    const clear = (dealer: Dealer) =>
        router.put(
            update.url(dealer.id),
            { shipping_payer: '', free_shipping_threshold: '' },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setBusy(dealer.id),
                onFinish: () => setBusy(null),
            },
        );

    const dialog = (dealer: Dealer, trigger: ReactNode) => (
        <ShippingRuleDialog
            key={`${dealer.id}-${JSON.stringify(dealer.shipping)}`}
            title={t('Bayiye özel kargo kuralı')}
            description={t(
                ':name için. Boş bırakılan alanlar bayi grubundan, grupta da yoksa genel kuraldan gelir.',
                { name: dealer.title },
            )}
            values={dealer.shipping}
            options={shippingOptions}
            override
            form={update.form(dealer.id)}
            trigger={trigger}
        />
    );

    const searching = query.trim().length >= 2;

    return (
        <>
            <Head title={t('Bayiye Özel Kurallar')} />

            <Page embedded>
                <PageTitle
                    compact
                    title={t('Bayiye Özel Kurallar')}
                    description={t(
                        'Kendi kargo kuralı olan bayiler. Bayiye özel kural bayi grubunun kuralının önüne geçer; ikisi de yoksa genel kural (:general) uygulanır.',
                        { general },
                    )}
                />

                <SectionCard
                    title={t('Bayiye kural tanımla')}
                    description={t(
                        'Bayi ünvanı, kodu ya da üye adı / e-postasıyla arayın.',
                    )}
                >
                    <div className="flex flex-col gap-3">
                        <div className="relative">
                            <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder={t('Bayi ara (en az 2 karakter)')}
                                className="pl-8"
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
                                        {t('Sonuç yok.')}
                                    </p>
                                ) : (
                                    results.map((d) => (
                                        <div
                                            key={d.id}
                                            className="flex items-center gap-3 border-b px-3 py-2 text-sm last:border-b-0"
                                        >
                                            <span className="flex-1">
                                                <DealerName dealer={d} />
                                            </span>
                                            <span className="text-muted-foreground">
                                                {d.rule ?? t('Gruptan')}
                                            </span>
                                            {dialog(
                                                d,
                                                <Button type="button" size="sm">
                                                    {d.rule ? (
                                                        <Pencil />
                                                    ) : (
                                                        <Plus />
                                                    )}
                                                    {d.rule
                                                        ? t('Düzenle')
                                                        : t('Kural tanımla')}
                                                </Button>,
                                            )}
                                        </div>
                                    ))
                                )}
                            </div>
                        )}
                    </div>
                </SectionCard>

                {dealers.data.length === 0 ? (
                    <Empty className="border">
                        <EmptyHeader>
                            <EmptyMedia variant="icon">
                                <Store />
                            </EmptyMedia>
                            <EmptyTitle>
                                {t('Bayiye özel kargo kuralı yok')}
                            </EmptyTitle>
                            <EmptyDescription>
                                {t(
                                    'Bütün bayiler grubunun ya da genel kuralı kullanıyor. Yukarıdan bayi arayıp kural tanımlayabilirsiniz.',
                                )}
                            </EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                ) : (
                    <TableCard
                        footer={
                            <DataPagination
                                paginator={dealers}
                                label={t('bayi')}
                            />
                        }
                    >
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Bayi')}</TableHead>
                                    <TableHead>{t('Kargo kuralı')}</TableHead>
                                    <TableHead className="w-0" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {dealers.data.map((d) => (
                                    <TableRow key={d.id}>
                                        <TableCell>
                                            <DealerName dealer={d} />
                                        </TableCell>
                                        <TableCell>{d.rule}</TableCell>
                                        <TableCell>
                                            <div className="flex items-center gap-1">
                                                {dialog(
                                                    d,
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                    >
                                                        <Pencil />
                                                        {t('Düzenle')}
                                                    </Button>,
                                                )}
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    disabled={busy !== null}
                                                    onClick={() => clear(d)}
                                                >
                                                    <X />
                                                    {t('Kaldır')}
                                                </Button>
                                            </div>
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

ShippingDealers.layout = {
    breadcrumbs: [
        { title: t('Kargo Yönetimi'), href: shippingIndex() },
        { title: t('Bayiye Özel Kurallar'), href: index() },
    ],
};
