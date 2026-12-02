import { Form, Head, Link } from '@inertiajs/react';
import { Save } from 'lucide-react';

import { Page, PageTitle, SectionCard } from '@/components/admin/page';
import { SelectField, TextField } from '@/components/shop/form-fields';
import { Button } from '@/components/ui/button';
import { FieldGroup } from '@/components/ui/field';
import { Spinner } from '@/components/ui/spinner';
import { t } from '@/lib/i18n';
import { index as carriersIndex } from '@/routes/panel/shop/carriers';
import { index as shippingIndex } from '@/routes/panel/shop/shipping';
import { edit, update } from '@/routes/panel/shop/shipping-settings';
import type { Option } from '@/types';

type Props = {
    settings: Record<string, string | null>;
    payerOptions: Option<string>[];
    /** Vitrin açık mı? Açıksa ziyaretçi / mağaza müşterisi kuralı gösterilir. */
    storefront: boolean;
    /** Sepette ilk seçili gelen aktif firma; yoksa null (sabit ücret geçerli). */
    activeCarrier: string | null;
};

export default function ShippingSettings({
    settings: s,
    payerOptions,
    storefront,
    activeCarrier,
}: Props) {
    return (
        <>
            <Head title={t('Kargo Ayarları')} />

            <Page embedded>
                <PageTitle
                    compact
                    title={t('Kargo Ayarları')}
                    description={
                        <>
                            {t('Kargo ücreti, sepetin toplam desisine göre')}{' '}
                            <Link
                                href={carriersIndex()}
                                className="font-medium text-primary underline"
                            >
                                {t('Kargo Firmaları')}
                            </Link>{' '}
                            {t(
                                "ekranındaki desi tablosundan hesaplanır. Tutarlar TL'dir. Bayi grubu ve bayi kendi kuralını taşıyabilir (bayi grubu / bayi ayarları).",
                            )}
                        </>
                    }
                />

                <Form {...update.form()} options={{ preserveScroll: true }}>
                    {({ processing, errors }) => (
                        <FieldGroup>
                            <SectionCard
                                title={t('Genel kural')}
                                description={t(
                                    'Kendi kuralı olmayan bütün bayilere uygulanır.',
                                )}
                            >
                                <div className="grid gap-4 md:grid-cols-2">
                                    <SelectField
                                        name="shipping_payer"
                                        label={t('Kargo ücreti')}
                                        options={payerOptions}
                                        defaultValue={s.shipping_payer}
                                        error={errors.shipping_payer}
                                        description={t(
                                            'Alıcı Öder: kargo ücreti siparişe eklenir, alıcı size öder. Ücretsiz Kargo: kargoyu siz ödersiniz. Teslimatta Kargoya: ücret siparişe eklenmez, alıcı teslim alırken kargo firmasına öder (alıcı ödemeli).',
                                        )}
                                        required
                                    />
                                    <TextField
                                        name="free_shipping_threshold"
                                        label={t('Ücretsiz kargo eşiği')}
                                        type="number"
                                        step="0.01"
                                        min={0}
                                        defaultValue={s.free_shipping_threshold}
                                        error={errors.free_shipping_threshold}
                                        description={t(
                                            'Sepet bu tutarı geçerse kargo ücretsiz. 0 = eşik yok.',
                                        )}
                                    />
                                    <TextField
                                        name="shipping_fee"
                                        label={t('Sabit kargo ücreti')}
                                        type="number"
                                        step="0.01"
                                        min={0}
                                        defaultValue={s.shipping_fee}
                                        error={errors.shipping_fee}
                                        description={
                                            activeCarrier
                                                ? t(
                                                      'Şu an kullanılmıyor: ücret :carrier desi tablosundan hesaplanıyor. Aktif kargo firması kalmazsa bu ücret kullanılır.',
                                                      {
                                                          carrier:
                                                              activeCarrier,
                                                      },
                                                  )
                                                : t(
                                                      'Aktif kargo firması yok: her siparişe bu ücret eklenir. 0 = ücretsiz.',
                                                  )
                                        }
                                    />
                                    <TextField
                                        name="default_product_desi"
                                        label={t('Varsayılan ürün desisi')}
                                        type="number"
                                        step="0.01"
                                        min={0}
                                        defaultValue={s.default_product_desi}
                                        error={errors.default_product_desi}
                                        description={t(
                                            'Desisi girilmemiş ürünler için adet başına kullanılır.',
                                        )}
                                    />
                                </div>
                            </SectionCard>

                            {storefront && (
                                <SectionCard
                                    title={t('Mağaza müşterileri (vitrin)')}
                                    description={t(
                                        'Site ziyaretçileri ve bayi olmayan müşteriler için ayrı kural. Boş bırakılan alan genel kuraldan gelir.',
                                    )}
                                >
                                    <div className="grid gap-4 md:grid-cols-2">
                                        <SelectField
                                            name="retail_shipping_payer"
                                            label={t('Kargo ücreti')}
                                            options={payerOptions}
                                            defaultValue={
                                                s.retail_shipping_payer
                                            }
                                            placeholder={t('Genel kural')}
                                            error={errors.retail_shipping_payer}
                                        />
                                        <TextField
                                            name="retail_free_shipping_threshold"
                                            label={t('Ücretsiz kargo eşiği')}
                                            type="number"
                                            step="0.01"
                                            min={0}
                                            placeholder={t('Genel kural')}
                                            defaultValue={
                                                s.retail_free_shipping_threshold
                                            }
                                            error={
                                                errors.retail_free_shipping_threshold
                                            }
                                            description={t(
                                                '0 = eşik yok, boş = genel kural.',
                                            )}
                                        />
                                    </div>
                                </SectionCard>
                            )}

                            <div className="flex justify-end">
                                <Button type="submit" disabled={processing}>
                                    {processing ? (
                                        <Spinner data-icon="inline-start" />
                                    ) : (
                                        <Save data-icon="inline-start" />
                                    )}
                                    {t('Kaydet')}
                                </Button>
                            </div>
                        </FieldGroup>
                    )}
                </Form>
            </Page>
        </>
    );
}

ShippingSettings.layout = {
    breadcrumbs: [
        { title: t('Kargo Yönetimi'), href: shippingIndex() },
        { title: t('Kargo Ayarları'), href: edit() },
    ],
};
