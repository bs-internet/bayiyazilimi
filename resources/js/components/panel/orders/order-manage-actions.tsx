import { Link, router } from '@inertiajs/react';
import { HandCoins, Link2, Pencil, Send, X } from 'lucide-react';
import { useState } from 'react';

import { CollectionDialog } from '@/components/ledger/collection-dialog';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useCan, useIsSuperAdmin } from '@/hooks/use-permissions';
import { toFixed } from '@/lib/decimal';
import { t } from '@/lib/i18n';
import { edit, paymentLink } from '@/routes/panel/shop/orders';
import type { Option } from '@/types';

/** Bayi siparişinin yönetim verisi (OrderController::manageProps). */
export type OrderManage = {
    account_id: string;
    edit_blocker: string | null;
    currency: string;
    payable: string | null;
    payable_formatted: string | null;
    confirms_on_collect: boolean;
    card_link: boolean;
    collection_types: Option<string>[];
};

/**
 * Bayi siparişinde: içeriği düzenle, tahsilat ekle (cari tahsilatı, bu sipariş
 * seçili) ve bayiye kartla ödeme bağlantısı gönder. Panelde kart bilgisi alınmaz.
 */
export function OrderManageActions({
    order,
    manage,
}: {
    order: { id: string; number: string; email: string | null };
    manage: OrderManage;
}) {
    const isSuperAdmin = useIsSuperAdmin();
    const canEdit = useCan('panel.shop.orders.edit') || isSuperAdmin;
    const canCollect = useCan('panel.shop.ledger.collect') || isSuperAdmin;
    const canLink = useCan('panel.shop.orders.payment-link') || isSuperAdmin;
    const [collectOpen, setCollectOpen] = useState(false);
    const [linkOpen, setLinkOpen] = useState(false);
    const [sending, setSending] = useState(false);

    const sendLink = () => {
        setSending(true);
        router.post(
            paymentLink.url(order.id),
            {},
            {
                preserveScroll: true,
                onSuccess: () => setLinkOpen(false),
                onFinish: () => setSending(false),
            },
        );
    };

    return (
        <>
            {canEdit &&
                (manage.edit_blocker === null ? (
                    <Button variant="outline" asChild>
                        <Link href={edit(order.id)}>
                            <Pencil data-icon="inline-start" />
                            {t('Düzenle')}
                        </Link>
                    </Button>
                ) : (
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <span tabIndex={0}>
                                <Button variant="outline" disabled>
                                    <Pencil data-icon="inline-start" />
                                    {t('Düzenle')}
                                </Button>
                            </span>
                        </TooltipTrigger>
                        <TooltipContent>{manage.edit_blocker}</TooltipContent>
                    </Tooltip>
                ))}
            {canCollect && manage.payable !== null && (
                <Button variant="outline" onClick={() => setCollectOpen(true)}>
                    <HandCoins data-icon="inline-start" />
                    {t('Tahsilat ekle')}
                </Button>
            )}
            {canLink && manage.card_link && (
                <Button variant="outline" onClick={() => setLinkOpen(true)}>
                    <Link2 data-icon="inline-start" />
                    {t('Ödeme bağlantısı')}
                </Button>
            )}

            {canCollect && manage.payable !== null && (
                <CollectionDialog
                    accountId={manage.account_id}
                    currency={manage.currency}
                    collectionTypes={manage.collection_types}
                    order={{
                        id: order.id,
                        number: order.number,
                        amount: toFixed(manage.payable),
                        notice: manage.confirms_on_collect
                            ? t(
                                  'Sipariş ödeme bekliyor; tahsilatla birlikte onaylanır (Hazırlanıyor) ve cariye borç yazılır.',
                              )
                            : null,
                    }}
                    open={collectOpen}
                    onOpenChange={setCollectOpen}
                />
            )}

            <AlertDialog open={linkOpen} onOpenChange={setLinkOpen}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('Kartla ödeme bağlantısı gönderilsin mi?')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t(
                                ':email adresine :amount tutarında ödeme bağlantısı gider. Bayi kendi panelinde siparişi açar ve kart bilgisini bankanın güvenli (3D) sayfasında kendisi girer; ödeme alınınca sipariş ödendi olur ve cariye işlenir.',
                                {
                                    email: order.email ?? '—',
                                    amount: manage.payable_formatted ?? '',
                                },
                            )}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={sending}>
                            <X />
                            {t('Vazgeç')}
                        </AlertDialogCancel>
                        <Button disabled={sending} onClick={sendLink}>
                            {sending ? <Spinner /> : <Send />}
                            {t('Gönder')}
                        </Button>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}
