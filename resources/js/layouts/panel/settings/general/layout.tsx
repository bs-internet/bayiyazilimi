import type { PropsWithChildren } from 'react';
import { SectionLayout } from '@/components/section-layout';
import { useSectionItems } from '@/hooks/use-section-items';
import { t } from '@/lib/i18n';
import { edit } from '@/routes/panel/settings/general';
import type { NavItem } from '@/types';

/** Menü kaydında "Genel Ayarlar" öğesinin anahtarı. */
const GENERAL_KEY = 'panel.settings.general';

const fallbackItems: NavItem[] = [
    {
        title: t('Genel Ayarlar'),
        href: edit(),
        icon: null,
    },
];

export default function PanelGeneralLayout({ children }: PropsWithChildren) {
    const items = useSectionItems(GENERAL_KEY, fallbackItems);

    return (
        <SectionLayout
            title={t('Genel Ayarlar')}
            description={t('Sistem genelindeki ayarları yönetin')}
            items={items}
        >
            {children}
        </SectionLayout>
    );
}
