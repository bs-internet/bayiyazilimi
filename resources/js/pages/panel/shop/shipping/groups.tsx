import { Head, Link, router } from '@inertiajs/react';
import { Check, UsersRound } from 'lucide-react';
import { useState } from 'react';

import { Page, PageTitle, TableCard } from '@/components/admin/page';
import InputError from '@/components/input-error';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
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

type Group = {
    id: string;
    name: string;
    dealers_count: number;
    rule: string | null;
    shipping: ShippingTermsValues;
};

type Props = {
    groups: Group[];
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
                        'Gruptaki bütün bayilere uygulanan kargo kuralı; değişiklik hemen kaydedilir. Boş bırakılan alan genel kuraldan (:general) gelir; bayiye özel kural gruptakinin önüne geçer.',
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
                                    <TableHead className="w-64">
                                        {t('Kargo ücreti')}
                                    </TableHead>
                                    <TableHead className="w-56">
                                        {t('Ücretsiz kargo eşiği')}
                                    </TableHead>
                                    <TableHead className="w-0" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {groups.map((g) => (
                                    <GroupRow
                                        key={g.id}
                                        group={g}
                                        options={shippingOptions}
                                    />
                                ))}
                            </TableBody>
                        </Table>
                    </TableCard>
                )}
            </Page>
        </>
    );
}

const INHERIT = '__inherit';

/** Grup satırı: kargo ücreti seçilince, eşik alandan çıkınca ya da Enter'da kaydedilir. */
function GroupRow({
    group: g,
    options,
}: {
    group: Group;
    options: Option<string>[];
}) {
    const [payer, setPayer] = useState(g.shipping.shipping_payer ?? INHERIT);
    const [threshold, setThreshold] = useState(
        g.shipping.free_shipping_threshold ?? '',
    );
    const [saving, setSaving] = useState(false);
    const [saved, setSaved] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    // Ücretsiz / alıcı ödemeli kuralda eşik anlamsızdır.
    const noThreshold = payer === 'seller' || payer === 'receiver';

    const save = (data: Partial<Record<keyof ShippingTermsValues, string>>) => {
        router.put(updateGroup.url(g.id), data, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                setSaving(true);
                setSaved(false);
            },
            onSuccess: () => {
                setErrors({});
                setSaved(true);
            },
            onError: (e) => setErrors(e),
            onFinish: () => setSaving(false),
        });
    };

    const saveThreshold = () => {
        if (threshold !== (g.shipping.free_shipping_threshold ?? '')) {
            save({ free_shipping_threshold: threshold });
        }
    };

    return (
        <TableRow>
            <TableCell>
                <span className="font-medium">{g.name}</span>{' '}
                <span className="text-muted-foreground">
                    {t(':count bayi', { count: String(g.dealers_count) })}
                </span>
            </TableCell>
            <TableCell>
                <Select
                    value={payer}
                    onValueChange={(value) => {
                        setPayer(value);
                        save({
                            shipping_payer: value === INHERIT ? '' : value,
                        });
                    }}
                    disabled={saving}
                >
                    <SelectTrigger
                        className="w-full"
                        aria-label={t('Kargo ücreti')}
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value={INHERIT}>
                            {t('Genel kural')}
                        </SelectItem>
                        {options.map((o) => (
                            <SelectItem key={o.value} value={o.value}>
                                {o.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <InputError message={errors.shipping_payer} />
            </TableCell>
            <TableCell>
                <Input
                    type="number"
                    min={0}
                    step="0.01"
                    aria-label={t('Ücretsiz kargo eşiği')}
                    placeholder={noThreshold ? '—' : t('Genel kural')}
                    value={noThreshold ? '' : threshold}
                    disabled={noThreshold || saving}
                    onChange={(e) => {
                        setThreshold(e.target.value);
                        setSaved(false);
                    }}
                    onBlur={saveThreshold}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            saveThreshold();
                        }
                    }}
                />
                <InputError message={errors.free_shipping_threshold} />
            </TableCell>
            <TableCell>
                <span className="flex size-5 items-center justify-center">
                    {saving ? (
                        <Spinner />
                    ) : saved ? (
                        <Check
                            className="size-4 text-emerald-600"
                            aria-label={t('Kaydedildi')}
                        />
                    ) : null}
                </span>
            </TableCell>
        </TableRow>
    );
}

ShippingGroups.layout = {
    breadcrumbs: [
        { title: t('Kargo Yönetimi'), href: shippingIndex() },
        { title: t('Bayi Grubu Kuralları'), href: groupsIndex() },
    ],
};
