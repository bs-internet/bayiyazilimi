import { Head, Link } from '@inertiajs/react';
import { Pencil, UsersRound } from 'lucide-react';

import { Page, PageTitle, TableCard } from '@/components/admin/page';
import { ShippingRuleDialog } from '@/components/shop/shipping-rule-dialog';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { t } from '@/lib/i18n';
import { index as dealerGroupsIndex } from '@/routes/panel/shop/dealer-groups';
import { index as shippingIndex } from '@/routes/panel/shop/shipping';
import {
    index as groupsIndex,
    update as updateGroup,
} from '@/routes/panel/shop/shipping/groups';
import type { Option, ShippingTermsValues } from '@/types';

type Props = {
    groups: {
        id: string;
        name: string;
        dealers_count: number;
        rule: string | null;
        shipping: ShippingTermsValues;
    }[];
    /** Genel kuralın etiketi (ör. "Siparişe eklenir"). */
    general: string;
    shippingOptions: Option<string>[];
};

export default function ShippingGroups({
    groups,
    general,
    shippingOptions,
}: Props) {
    return (
        <>
            <Head title={t('Bayi Grubu Kuralları')} />

            <Page embedded>
                <PageTitle
                    compact
                    title={t('Bayi Grubu Kuralları')}
                    description={t(
                        'Gruptaki bütün bayilere uygulanan kargo kuralı. Kuralı olmayan grup genel kuralı (:general) kullanır; bayiye özel kural gruptakinin önüne geçer.',
                        { general },
                    )}
                />

                {groups.length === 0 ? (
                    <Empty className="border">
                        <EmptyHeader>
                            <EmptyMedia variant="icon">
                                <UsersRound />
                            </EmptyMedia>
                            <EmptyTitle>{t('Bayi grubu yok')}</EmptyTitle>
                            <EmptyDescription>
                                {t('Bayi grupları Bayiler bölümünden eklenir.')}{' '}
                                <Link
                                    href={dealerGroupsIndex()}
                                    className="font-medium text-primary underline"
                                >
                                    {t('Bayi Grupları')}
                                </Link>
                            </EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                ) : (
                    <TableCard>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Grup')}</TableHead>
                                    <TableHead>{t('Kargo kuralı')}</TableHead>
                                    <TableHead className="w-0" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {groups.map((g) => (
                                    <TableRow key={g.id}>
                                        <TableCell>
                                            <span className="font-medium">
                                                {g.name}
                                            </span>{' '}
                                            <span className="text-muted-foreground">
                                                {t(':count bayi', {
                                                    count: String(
                                                        g.dealers_count,
                                                    ),
                                                })}
                                            </span>
                                        </TableCell>
                                        <TableCell>
                                            {g.rule ?? (
                                                <span className="text-muted-foreground">
                                                    {t('Genel kural')}
                                                </span>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <ShippingRuleDialog
                                                key={`${g.id}-${JSON.stringify(g.shipping)}`}
                                                title={t('Kargo kuralı')}
                                                description={t(
                                                    ':name grubundaki bayilere uygulanır.',
                                                    { name: g.name },
                                                )}
                                                values={g.shipping}
                                                options={shippingOptions}
                                                form={updateGroup.form(g.id)}
                                                trigger={
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        aria-label={t(
                                                            'Düzenle',
                                                        )}
                                                    >
                                                        <Pencil />
                                                    </Button>
                                                }
                                            />
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </TableCard>
                )}
            </Page>
        </>
    );
}

ShippingGroups.layout = {
    breadcrumbs: [
        { title: t('Kargo Yönetimi'), href: shippingIndex() },
        { title: t('Bayi Grubu Kuralları'), href: groupsIndex() },
    ],
};
