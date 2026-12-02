import { useState } from 'react';

import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { t } from '@/lib/i18n';
import type { Option, ShippingTermsValues } from '@/types';

const INHERIT = '__inherit';

/**
 * Kargo kuralı: kargoyu kim öder (siparişe eklenir / ücretsiz / alıcı ödemeli) ve
 * ücretsiz kargo eşiği. Bayi grubunda boş = genel kural; bayide (`override`) boş = gruptan.
 */
export function ShippingTermsFields({
    values,
    options,
    override = false,
    errors,
}: {
    values?: ShippingTermsValues | null;
    options: Option<string>[];
    override?: boolean;
    errors: Partial<Record<string, string>>;
}) {
    const [payer, setPayer] = useState(values?.shipping_payer ?? INHERIT);
    const inherit = override ? t('Gruptan') : t('Genel kural');

    return (
        <div className="flex flex-col gap-4 rounded-lg border p-4">
            <div>
                <div className="text-sm font-semibold">{t('Kargo')}</div>
                <p className="text-sm text-muted-foreground">
                    {override
                        ? t(
                              'Bu bayiye özel kargo kuralı. Boş bırakılan alanlar bayi grubundan, grupta da yoksa Kargo Ayarları’ndan gelir.',
                          )
                        : t(
                              'Gruptaki bayilere uygulanacak kargo kuralı. Boş bırakılan alanlar Kargo Ayarları’ndan gelir.',
                          )}
                </p>
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <input
                        type="hidden"
                        name="shipping_payer"
                        value={payer === INHERIT ? '' : payer}
                    />
                    <Label>{t('Kargo ücreti')}</Label>
                    <Select value={payer} onValueChange={setPayer}>
                        <SelectTrigger className="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={INHERIT}>{inherit}</SelectItem>
                            {options.map((o) => (
                                <SelectItem key={o.value} value={o.value}>
                                    {o.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <InputError message={errors.shipping_payer} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="free_shipping_threshold">
                        {t('Ücretsiz kargo eşiği')}
                    </Label>
                    <Input
                        id="free_shipping_threshold"
                        name="free_shipping_threshold"
                        type="number"
                        min={0}
                        step="0.01"
                        placeholder={inherit}
                        defaultValue={values?.free_shipping_threshold ?? ''}
                        disabled={payer === 'seller' || payer === 'receiver'}
                    />
                    <p className="text-sm text-muted-foreground">
                        {t('0 = eşik yok, boş = :inherit.', {
                            inherit: inherit.toLocaleLowerCase('tr'),
                        })}
                    </p>
                    <InputError message={errors.free_shipping_threshold} />
                </div>
            </div>
        </div>
    );
}
