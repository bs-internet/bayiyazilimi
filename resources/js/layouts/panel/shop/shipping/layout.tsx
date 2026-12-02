import type { PropsWithChildren } from 'react';
import { SectionLayout } from '@/components/section-layout';
import { useSectionItems } from '@/hooks/use-section-items';
import { t } from '@/lib/i18n';

/** Menü kaydında "Kargo Yönetimi" öğesinin anahtarı. */
const SHIPPING_KEY = 'panel.shop.shipping';

export default function PanelShippingLayout({ children }: PropsWithChildren) {
    return (
        <SectionLayout
            title={t('Kargo Yönetimi')}
            description={t(
                'Kargo ücretinin kuralları, kargo firmaları ve desi fiyatları.',
            )}
            items={useSectionItems(SHIPPING_KEY, [])}
        >
            {children}
        </SectionLayout>
    );
}
