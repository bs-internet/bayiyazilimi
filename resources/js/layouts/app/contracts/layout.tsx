import type { PropsWithChildren } from 'react';
import { SectionLayout } from '@/components/section-layout';
import { useSectionItems } from '@/hooks/use-section-items';
import { t } from '@/lib/i18n';

/**
 * Bayi paneli › Sözleşmeler: yayındaki sözleşmeler iç menüde (menü kaydında
 * Sözleşmeler öğesinin alt öğeleri; Tanımlamalar → Sözleşmeler'den yönetilir).
 */
export default function AppContractsLayout({ children }: PropsWithChildren) {
    const items = useSectionItems('app.shop.contracts.index');

    return (
        <SectionLayout
            title={t('Sözleşmeler')}
            description={t('Satış, iade, üyelik ve KVKK metinleri.')}
            items={items}
        >
            {children}
        </SectionLayout>
    );
}
