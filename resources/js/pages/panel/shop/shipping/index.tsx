import { Head, Link } from '@inertiajs/react';

import { Page, PageTitle, SectionCard } from '@/components/admin/page';
import { SectionOverview } from '@/components/section-overview';
import type { OverviewSummary } from '@/components/section-overview';
import { t } from '@/lib/i18n';
import { index as dealerGroupsIndex } from '@/routes/panel/shop/dealer-groups';
import { index } from '@/routes/panel/shop/shipping';

type Rule = { id: string; rule: string | null };

type Props = {
    summaries: Record<string, OverviewSummary>;
    /** Genel kuralın etiketi (ör. "Siparişe eklenir"). */
    general: string;
    groups: (Rule & { name: string; dealers_count: number })[] | null;
    dealers: {
        total: number;
        items: (Rule & {
            code: string;
            title: string;
            group: string | null;
            url: string | null;
        })[];
    } | null;
    products: {
        total: number;
        items: {
            id: string;
            name: string;
            sku: string;
            url: string | null;
        }[];
    } | null;
    limit: number;
};

function MaybeLink({
    url,
    children,
}: {
    url: string | null;
    children: string;
}) {
    return url ? (
        <Link href={url} className="font-medium hover:underline">
            {children}
        </Link>
    ) : (
        <span className="font-medium">{children}</span>
    );
}

function Empty({ children }: { children: string }) {
    return <p className="text-sm text-muted-foreground">{children}</p>;
}

function More({ total, limit }: { total: number; limit: number }) {
    return total > limit ? (
        <p className="pt-2 text-sm text-muted-foreground">
            {t('İlk :limit kayıt gösteriliyor (toplam :total).', {
                limit: String(limit),
                total: String(total),
            })}
        </p>
    ) : null;
}

export default function ShippingOverview({
    summaries,
    general,
    groups,
    dealers,
    products,
    limit,
}: Props) {
    return (
        <>
            <Head title={t('Kargo Yönetimi')} />

            <Page embedded>
                <PageTitle
                    compact
                    title={t('Genel Bakış')}
                    description={t(
                        'Kural sırası: bayiye özel kural, yoksa bayi grubunun kuralı, yoksa genel kural (:general). Ücretsiz kargolu ürünler desi hesabına girmez.',
                        { general },
                    )}
                />

                <SectionOverview
                    parentKey="panel.shop.shipping"
                    overviewKey="panel.shop.shipping.index"
                    summaries={summaries}
                />

                {groups !== null && (
                    <SectionCard
                        title={t('Kendi kuralı olan bayi grupları')}
                        description={t(
                            'Kural, bayi grubu düzenlenirken seçilir.',
                        )}
                        action={
                            <Link
                                href={dealerGroupsIndex()}
                                className="text-sm font-medium text-primary underline"
                            >
                                {t('Bayi Grupları')}
                            </Link>
                        }
                    >
                        {groups.length === 0 ? (
                            <Empty>
                                {t('Bütün gruplar genel kuralı kullanıyor.')}
                            </Empty>
                        ) : (
                            <ul className="divide-y text-sm">
                                {groups.map((g) => (
                                    <li
                                        key={g.id}
                                        className="flex flex-wrap items-center justify-between gap-2 py-2"
                                    >
                                        <span className="font-medium">
                                            {g.name}{' '}
                                            <span className="font-normal text-muted-foreground">
                                                {t(':count bayi', {
                                                    count: String(
                                                        g.dealers_count,
                                                    ),
                                                })}
                                            </span>
                                        </span>
                                        <span className="text-muted-foreground">
                                            {g.rule}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </SectionCard>
                )}

                {dealers !== null && (
                    <SectionCard
                        title={t('Kendi kuralı olan bayiler')}
                        description={t(
                            'Kural, bayi kartındaki Bayi ayarları penceresinden seçilir; boş alanlar gruptan gelir.',
                        )}
                    >
                        {dealers.items.length === 0 ? (
                            <Empty>
                                {t(
                                    'Hiçbir bayinin kendine özel kargo kuralı yok.',
                                )}
                            </Empty>
                        ) : (
                            <ul className="divide-y text-sm">
                                {dealers.items.map((d) => (
                                    <li
                                        key={d.id}
                                        className="flex flex-wrap items-center justify-between gap-2 py-2"
                                    >
                                        <span>
                                            <MaybeLink url={d.url}>
                                                {d.title}
                                            </MaybeLink>{' '}
                                            <span className="text-muted-foreground">
                                                {d.code}
                                                {d.group ? ` · ${d.group}` : ''}
                                            </span>
                                        </span>
                                        <span className="text-muted-foreground">
                                            {d.rule}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <More total={dealers.total} limit={limit} />
                    </SectionCard>
                )}

                {products !== null && (
                    <SectionCard
                        title={t('Ücretsiz kargolu ürünler')}
                        description={t(
                            'Ürün düzenleme ekranındaki "Ücretsiz kargo" işareti. Sepetteki ürünlerin hepsi işaretliyse kargo ücretsizdir.',
                        )}
                    >
                        {products.items.length === 0 ? (
                            <Empty>{t('Ücretsiz kargolu ürün yok.')}</Empty>
                        ) : (
                            <ul className="divide-y text-sm">
                                {products.items.map((p) => (
                                    <li
                                        key={p.id}
                                        className="flex flex-wrap items-center justify-between gap-2 py-2"
                                    >
                                        <MaybeLink url={p.url}>
                                            {p.name}
                                        </MaybeLink>
                                        <span className="text-muted-foreground">
                                            {p.sku}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <More total={products.total} limit={limit} />
                    </SectionCard>
                )}
            </Page>
        </>
    );
}

ShippingOverview.layout = {
    breadcrumbs: [{ title: t('Kargo Yönetimi'), href: index() }],
};
