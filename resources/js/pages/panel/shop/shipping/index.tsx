import { Head } from '@inertiajs/react';

import { Page, PageTitle } from '@/components/admin/page';
import { SectionOverview } from '@/components/section-overview';
import type { OverviewSummary } from '@/components/section-overview';
import { t } from '@/lib/i18n';
import { index } from '@/routes/panel/shop/shipping';

type Props = {
    summaries: Record<string, OverviewSummary>;
    /** Genel kuralın etiketi (ör. "Siparişe eklenir"). */
    general: string;
};

export default function ShippingOverview({ summaries, general }: Props) {
    return (
        <>
            <Head title={t('Kargo Yönetimi')} />

            <Page embedded>
                <PageTitle
                    compact
                    title={t('Genel Bakış')}
                    description={t(
                        'Kural sırası: bayiye özel kural, yoksa bayi grubunun kuralı, yoksa genel kural (:general). Ücretsiz kargolu ürünler kargo hesabına girmez.',
                        { general },
                    )}
                />

                <SectionOverview
                    parentKey="panel.shop.shipping"
                    overviewKey="panel.shop.shipping.index"
                    summaries={summaries}
                />
            </Page>
        </>
    );
}

ShippingOverview.layout = {
    breadcrumbs: [{ title: t('Kargo Yönetimi'), href: index() }],
};
