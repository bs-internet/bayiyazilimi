import type { PropsWithChildren } from 'react';
import { SectionLayout } from '@/components/section-layout';
import { useSectionItems } from '@/hooks/use-section-items';
import { t } from '@/lib/i18n';
import { index } from '@/routes/panel/settings/extensions';
import type { NavItem } from '@/types';

/** Menü kaydında "Eklentiler" bölümünün anahtarı. */
const EXTENSIONS_KEY = 'panel.settings.extensions';

const fallbackItems: NavItem[] = [
    {
        title: t('Eklentiler'),
        href: index(),
        icon: null,
    },
];

export default function PanelExtensionsLayout({ children }: PropsWithChildren) {
    const items = useSectionItems(EXTENSIONS_KEY, fallbackItems);

    return (
        <SectionLayout
            title={t('Eklentiler')}
            description={t('Sisteminize özellik katan eklentiler ve temalar')}
            items={items}
        >
            {children}
        </SectionLayout>
    );
}
