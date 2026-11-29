import type { PropsWithChildren } from 'react';
import { SectionLayout } from '@/components/section-layout';
import { useSectionItems } from '@/hooks/use-section-items';
import { t } from '@/lib/i18n';
import { index } from '@/routes/panel/settings/api-tokens';
import type { NavItem } from '@/types';

const fallbackItems: NavItem[] = [
    {
        title: t('API Anahtarları'),
        href: index(),
        icon: null,
    },
];

export default function PanelApiTokensLayout({ children }: PropsWithChildren) {
    // Bölüm menüsü menü kaydından (modüllerin eklediği sayfalar dahil).
    const items = useSectionItems('panel.settings.api-tokens', fallbackItems);

    return (
        <SectionLayout
            title={t('API Anahtarları')}
            description={t(
                'ERP, muhasebe ve özel entegrasyonların REST API erişimi',
            )}
            items={items}
        >
            {children}
        </SectionLayout>
    );
}
