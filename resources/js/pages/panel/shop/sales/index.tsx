import { Head } from '@inertiajs/react';

import { Page, PageTitle } from '@/components/admin/page';
import { SectionOverview } from '@/components/section-overview';
import type { OverviewSummary } from '@/components/section-overview';
import { t } from '@/lib/i18n';
import { index } from '@/routes/panel/shop/sales';

type Props = {
    summaries: Record<string, OverviewSummary>;
};

export default function SalesOverview({ summaries }: Props) {
    return (
        <>
            <Head title={t('Satış ve Ödeme')} />

            <Page embedded>
                <PageTitle
                    compact
                    title={t('Genel Bakış')}
                    description={t(
                        'Fiyat gösterimi, teklif ve iade süreleri, ödeme yöntemleri, havale hesapları ve KDV oranları.',
                    )}
                />

                <SectionOverview
                    parentKey="panel.shop.sales"
                    overviewKey="panel.shop.sales.index"
                    summaries={summaries}
                />
            </Page>
        </>
    );
}

SalesOverview.layout = {
    breadcrumbs: [{ title: t('Satış ve Ödeme'), href: index() }],
};
