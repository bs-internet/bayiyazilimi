import type { PropsWithChildren } from 'react';
import { SectionLayout } from '@/components/section-layout';
import { useSectionItems } from '@/hooks/use-section-items';
import { t } from '@/lib/i18n';
import {
    edit,
    notifications,
    security,
    sessions,
} from '@/routes/panel/profile';
import { edit as editAppearance } from '@/routes/panel/profile/appearance';

import type { NavItem } from '@/types';

const sidebarNavItems: NavItem[] = [
    {
        title: t('Bilgilerim'),
        href: edit(),
        icon: null,
    },
    {
        title: t('Bildirimler'),
        href: notifications(),
        icon: null,
    },
    {
        title: t('Oturum Kayıtları'),
        href: sessions(),
        icon: null,
    },
    {
        title: t('Güvenlik'),
        href: security(),
        icon: null,
    },
    {
        title: t('Tercihler'),
        href: editAppearance(),
        icon: null,
    },
];

export default function PanelProfileLayout({ children }: PropsWithChildren) {
    // Bölüm menüsü menü kaydından (modüllerin eklediği sayfalar dahil).
    const items = useSectionItems('panel.profile', sidebarNavItems);

    return (
        <SectionLayout
            title={t('Bilgilerim')}
            description={t(
                'Profil bilgilerinizi ve hesap ayarlarınızı yönetin',
            )}
            items={items}
        >
            {children}
        </SectionLayout>
    );
}
