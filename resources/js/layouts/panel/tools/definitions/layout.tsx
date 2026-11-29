import type { PropsWithChildren } from 'react';
import { SectionLayout } from '@/components/section-layout';
import { useSectionItems } from '@/hooks/use-section-items';
import { t } from '@/lib/i18n';
import { index as countriesIndex } from '@/routes/panel/tools/definitions/countries';
import { index as currenciesIndex } from '@/routes/panel/tools/definitions/currencies';
import { index as languagesIndex } from '@/routes/panel/tools/definitions/languages';
import { index as taxesIndex } from '@/routes/panel/tools/definitions/taxes';
import type { NavItem } from '@/types';

/** Menü kaydında "Tanımlamalar" öğesinin anahtarı. */
const DEFINITIONS_KEY = 'panel.tools.definitions';

const fallbackItems: NavItem[] = [
    {
        title: t('Diller'),
        href: languagesIndex(),
        icon: null,
    },
    {
        title: t('Bölgeler'),
        href: countriesIndex(),
        icon: null,
    },
    {
        title: t('Para Birimleri'),
        href: currenciesIndex(),
        icon: null,
    },
    {
        title: t('Vergi Oranları'),
        href: taxesIndex(),
        icon: null,
    },
];

/** Bölümün giriş sayfası (Genel Bakış) menü anahtarı. */
const OVERVIEW_KEY = 'panel.tools.definitions.index';

/** İç menü: Genel Bakış en üstte, gerisi alfabetik. */
function byTitle(a: NavItem, b: NavItem): number {
    if (a.key === OVERVIEW_KEY || b.key === OVERVIEW_KEY) {
        return a.key === OVERVIEW_KEY ? -1 : 1;
    }

    return a.title.localeCompare(b.title, 'tr');
}

export default function PanelDefinitionsLayout({
    children,
}: PropsWithChildren) {
    const items = useSectionItems(DEFINITIONS_KEY, fallbackItems, byTitle);

    return (
        <SectionLayout
            title={t('Tanımlamalar')}
            description={t(
                'Sistem genelinde kullanılan tanımlama bilgilerini yönetin',
            )}
            items={items}
        >
            {children}
        </SectionLayout>
    );
}
