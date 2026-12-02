import { Form } from '@inertiajs/react';
import { CreditCard, X } from 'lucide-react';
import { useState } from 'react';

import InputError from '@/components/input-error';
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
import { pay } from '@/routes/app/shop/orders';

export type OrderCardPayment = {
    /** Ödenecek açık tutar (biçimlenmiş, ana para biriminde). */
    amount: string;
    gateways: { value: string; label: string }[];
    /** Ödeme bağlantısından gelindi (?ode=1): pencere açık başlar. */
    open: boolean;
};

/**
 * Bayi siparişinin açık tutarını kartla öder; ödeme sağlayıcının güvenli (3D)
 * sayfasında yapılır. Yöneticinin gönderdiği ödeme bağlantısı buraya açılır.
 */
export function OrderCardPayButton({
    orderId,
    orderNumber,
    data,
}: {
    orderId: string;
    orderNumber: string;
    data: OrderCardPayment;
}) {
    const [open, setOpen] = useState(data.open);
    const [gateway, setGateway] = useState(data.gateways[0]?.value ?? '');

    return (
        <>
            <Button onClick={() => setOpen(true)}>
                <CreditCard data-icon="inline-start" />
                {t('Kartla öde')}
            </Button>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {t('Sipariş :number ödemesi', {
                                number: orderNumber,
                            })}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                ':amount tutarındaki ödeme güvenli ödeme sayfasında (3D Secure) yapılır; kart bilgileriniz bizde saklanmaz.',
                                { amount: data.amount },
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <Form
                        {...pay.form(orderId)}
                        className="flex flex-col gap-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <input
                                    type="hidden"
                                    name="gateway"
                                    value={gateway}
                                />
                                {data.gateways.length > 1 && (
                                    <div className="grid gap-2">
                                        <Label>{t('Ödeme sağlayıcısı')}</Label>
                                        <Select
                                            value={gateway}
                                            onValueChange={setGateway}
                                        >
                                            <SelectTrigger className="w-full">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {data.gateways.map((g) => (
                                                    <SelectItem
                                                        key={g.value}
                                                        value={g.value}
                                                    >
                                                        {g.label}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                )}
                                <InputError message={errors.gateway} />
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
                                        {processing ? (
                                            <Spinner />
                                        ) : (
                                            <CreditCard />
                                        )}
                                        {t('Ödemeye geç')}
                                    </Button>
                                </DialogFooter>
                            </>
                        )}
                    </Form>
                </DialogContent>
            </Dialog>
        </>
    );
}
