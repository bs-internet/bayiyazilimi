import type { PropsWithChildren } from 'react';
import { SectionLayout } from '@/components/section-layout';
import { useSectionItems } from '@/hooks/use-section-items';
import { t } from '@/lib/i18n';

/** Menü kaydında "Satış ve Ödeme" öğesinin anahtarı. */
const SALES_KEY = 'panel.shop.sales';

export default function PanelSalesLayout({ children }: PropsWithChildren) {
    return (
        <SectionLayout
            title={t('Satış ve Ödeme')}
            description={t(
                'Satış kuralları, ödeme yöntemleri, banka hesapları ve vergi oranları.',
            )}
            items={useSectionItems(SALES_KEY, [])}
        >
            {children}
        </SectionLayout>
    );
}
