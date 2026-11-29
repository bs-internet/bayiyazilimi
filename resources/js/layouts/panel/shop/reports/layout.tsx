import type { PropsWithChildren } from 'react';
import { SectionLayout } from '@/components/section-layout';
import { useSectionItems } from '@/hooks/use-section-items';
import { t } from '@/lib/i18n';

/** Sekmede "Rapor" sözcüğü tekrar etmesin: "Satış Raporu" → "Satış". */
const shortTitle = (title: string) => title.replace(/\s+Raporu$/u, '');

/**
 * Müşteriler › Raporlar: başlığın altında rapor sekmeleri (menü kaydında
 * Raporlar öğesinin alt öğeleri; kullanıcının görebildiği raporlar).
 */
export default function PanelReportsLayout({ children }: PropsWithChildren) {
    const items = useSectionItems('panel.shop.reports.index', [], undefined, {
        icons: true,
    }).map((item) => ({ ...item, title: shortTitle(item.title) }));

    return (
        <SectionLayout
            bare
            nav="top"
            title={t('Raporlar')}
            description={t(
                "Satış, ürün, müşteri, stok, teklif, kampanya ve iade raporları; Excel'e aktarılabilir.",
            )}
            items={items}
        >
            {children}
        </SectionLayout>
    );
}
