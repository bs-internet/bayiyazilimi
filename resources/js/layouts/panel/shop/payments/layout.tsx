import type { PropsWithChildren } from 'react';
import { SectionLayout } from '@/components/section-layout';
import { useSectionItems } from '@/hooks/use-section-items';
import { t } from '@/lib/i18n';

/** Menü kaydında "Ödemeler" öğesinin anahtarı. */
const PAYMENTS_KEY = 'panel.shop.ledger';

export default function PanelPaymentsLayout({ children }: PropsWithChildren) {
    return (
        <SectionLayout
            title={t('Ödemeler')}
            description={t(
                'Tahsilatlar, havale bildirimleri ve vadesi geçen borçlar.',
            )}
            items={useSectionItems(PAYMENTS_KEY, [])}
        >
            {children}
        </SectionLayout>
    );
}
