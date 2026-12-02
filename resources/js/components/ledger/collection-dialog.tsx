import { Form } from '@inertiajs/react';
import { Save, X } from 'lucide-react';
import { useState } from 'react';

import InputError from '@/components/input-error';
import { OpenOrderPicker } from '@/components/ledger/open-order-picker';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { t } from '@/lib/i18n';
import { collect } from '@/routes/panel/shop/ledger';
import type { LedgerOpenOrder, Option } from '@/types';

const today = () => new Date().toISOString().slice(0, 10);

/**
 * Cari tahsilat formu (nakit, havale, POS, mahsup, çek / senet). Cari ekranında
 * açık siparişler seçilebilir; sipariş ekranında o sipariş sabittir ve tutar
 * siparişin açık tutarıyla başlar.
 */
export function CollectionDialog({
    accountId,
    currency,
    collectionTypes,
    openOrders = [],
    order,
    open,
    onOpenChange,
}: {
    accountId: string;
    currency: string;
    collectionTypes: Option<string>[];
    openOrders?: LedgerOpenOrder[];
    /** Sipariş ekranından: tahsilat bu siparişi kapatır. */
    order?: {
        id: string;
        number: string;
        amount: string | null;
        notice?: string | null;
    };
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const [type, setType] = useState(collectionTypes[0]?.value ?? 'cash');
    const instrument = type === 'cheque' || type === 'promissory_note';

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('Tahsilat ekle')}</DialogTitle>
                    <DialogDescription>
                        {order
                            ? t(
                                  'Tahsilat cariye alacak olarak yazılır ( :currency) ve önce :number siparişini kapatır.',
                                  { currency, number: order.number },
                              )
                            : t(
                                  'Tahsilat cariye alacak olarak yazılır ( :currency).',
                                  { currency },
                              )}
                    </DialogDescription>
                    {order?.notice ? (
                        <p className="text-sm text-muted-foreground">
                            {order.notice}
                        </p>
                    ) : null}
                </DialogHeader>
                <Form
                    {...collect.form(accountId)}
                    options={{ preserveScroll: true }}
                    onSuccess={() => onOpenChange(false)}
                    resetOnSuccess
                    className="flex flex-col gap-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <input type="hidden" name="type" value={type} />
                            {order ? (
                                <input
                                    type="hidden"
                                    name="order_ids[]"
                                    value={order.id}
                                />
                            ) : null}
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label>{t('Tür')}</Label>
                                    <Select
                                        value={type}
                                        onValueChange={setType}
                                    >
                                        <SelectTrigger>
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {collectionTypes.map((t) => (
                                                <SelectItem
                                                    key={t.value}
                                                    value={t.value}
                                                >
                                                    {t.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <InputError message={errors.type} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="collect_amount">
                                        {t('Tutar (:currency)', {
                                            currency,
                                        })}
                                    </Label>
                                    <Input
                                        id="collect_amount"
                                        name="amount"
                                        type="number"
                                        step="0.01"
                                        min="0.01"
                                        defaultValue={order?.amount ?? ''}
                                        required
                                    />
                                    <InputError message={errors.amount} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="collect_date">
                                        {t('Tarih')}
                                    </Label>
                                    <Input
                                        id="collect_date"
                                        name="date"
                                        type="date"
                                        defaultValue={today()}
                                        max={today()}
                                    />
                                    <InputError message={errors.date} />
                                </div>
                            </div>
                            {instrument && (
                                <div className="grid gap-4 rounded-lg border p-4 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="collect_serial">
                                            {t('Seri no')}
                                        </Label>
                                        <Input
                                            id="collect_serial"
                                            name="serial_no"
                                            maxLength={64}
                                            required
                                        />
                                        <InputError
                                            message={errors.serial_no}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="collect_due">
                                            {t('Vade')}
                                        </Label>
                                        <Input
                                            id="collect_due"
                                            name="due_date"
                                            type="date"
                                            required
                                        />
                                        <InputError message={errors.due_date} />
                                    </div>
                                    {type === 'cheque' && (
                                        <>
                                            <div className="grid gap-2">
                                                <Label htmlFor="collect_bank">
                                                    {t('Banka')}
                                                </Label>
                                                <Input
                                                    id="collect_bank"
                                                    name="bank_name"
                                                    maxLength={255}
                                                />
                                            </div>
                                            <div className="grid gap-2">
                                                <Label htmlFor="collect_branch">
                                                    {t('Şube')}
                                                </Label>
                                                <Input
                                                    id="collect_branch"
                                                    name="branch"
                                                    maxLength={255}
                                                />
                                            </div>
                                        </>
                                    )}
                                    <div className="grid gap-2">
                                        <Label htmlFor="collect_drawer">
                                            {type === 'cheque'
                                                ? t('Keşideci')
                                                : t('Borçlu')}
                                        </Label>
                                        <Input
                                            id="collect_drawer"
                                            name="drawer"
                                            maxLength={255}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="collect_image">
                                            {t('Görsel (isteğe bağlı)')}
                                        </Label>
                                        <Input
                                            id="collect_image"
                                            name="image"
                                            type="file"
                                            accept="image/*,application/pdf"
                                        />
                                        <InputError message={errors.image} />
                                    </div>
                                </div>
                            )}
                            <div className="grid gap-2">
                                <Label htmlFor="collect_description">
                                    {t('Açıklama')}
                                </Label>
                                <Input
                                    id="collect_description"
                                    name="description"
                                    maxLength={255}
                                    placeholder={t('Ör. dekont no, banka')}
                                />
                                <InputError message={errors.description} />
                            </div>
                            {order ? (
                                <InputError message={errors.order_ids} />
                            ) : (
                                <OpenOrderPicker
                                    orders={openOrders}
                                    error={errors.order_ids}
                                />
                            )}
                            <DialogFooter>
                                <DialogClose asChild>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        disabled={processing}
                                    >
                                        <X />
                                        {t('Vazgeç')}
                                    </Button>
                                </DialogClose>
                                <Button type="submit" disabled={processing}>
                                    {processing ? <Spinner /> : <Save />}
                                    {t('Kaydet')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
