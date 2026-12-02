import { Head, Link, useForm } from '@inertiajs/react';
import { Save, X } from 'lucide-react';
import { useCallback, useMemo } from 'react';

import { OrderStatusBadge } from '@/components/account/status-badge';
import {
    EntityLayout,
    EntityMain,
    Page,
    PageTitle,
    SectionCard,
    TotalsList,
} from '@/components/admin/page';
import { FormActions } from '@/components/confirm-delete';
import InputError from '@/components/input-error';
import { LineItemsCard } from '@/components/panel/quotes/line-items-card';
import {
    blank,
    computeTotals,
    lineFromItem,
    lineFromProduct,
} from '@/components/panel/quotes/lines';
import type { Line, PickerProduct } from '@/components/panel/quotes/lines';
import { ProductFinder } from '@/components/panel/quotes/product-finder';
import type { SearchSelectOption } from '@/components/search-select';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Field, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { isPositive, toFixed, toInput } from '@/lib/decimal';
import type { DecimalInput } from '@/lib/decimal';
import { formatMoney } from '@/lib/format';
import { t } from '@/lib/i18n';
import {
    index,
    products as productsRoute,
    show,
    update,
} from '@/routes/panel/shop/orders';

type EditItem = Omit<Line, 'gross_price' | 'total_price'> & {
    campaign: string | null;
};

type Props = {
    order: {
        id: string;
        number: string;
        status: string;
        status_label: string;
        customer: string;
        currency_code: string;
        grand_total_formatted: string;
        shipping_total: string;
        payment_method_label: string;
        payment_adjustment_label: string | null;
        has_debit: boolean;
        items: EditItem[];
    };
    categories: SearchSelectOption[];
    brands: SearchSelectOption[];
};

type FormData = {
    items: Line[];
    shipping_total: string;
    note: string;
    notify: boolean;
};

/**
 * Bayi siparişinin içeriğini düzenleme: ürün ekle / çıkar, adet ve KDV hariç
 * birim fiyat, kargo. Değişmeyen ürünün satırları (kampanya indirimiyle) korunur.
 */
export default function OrderEdit({ order, categories, brands }: Props) {
    const form = useForm<FormData>({
        items: order.items.map(lineFromItem),
        shipping_total: toInput(order.shipping_total, 2),
        note: '',
        notify: true,
    });
    const { data, setData, errors, processing } = form;
    const fieldErrors = errors as Record<string, string | undefined>;
    const campaignLines = order.items.filter((i) => i.campaign).length;

    const money = (value: DecimalInput) =>
        formatMoney(value, order.currency_code);

    const selected = useMemo(
        () => new Set(data.items.map((line) => line.product_id)),
        [data.items],
    );
    const totals = useMemo(
        () => computeTotals(data.items, data.shipping_total || 0),
        [data.items, data.shipping_total],
    );
    const searchUrl = useCallback(
        (query: Record<string, string>) =>
            productsRoute.url(order.id, { query }),
        [order.id],
    );

    const addLine = (product: PickerProduct) =>
        setData('items', [...data.items, lineFromProduct(product)]);

    const submit = () => {
        form.transform((d) => ({
            ...d,
            shipping_total: blank(d.shipping_total) ? '0' : d.shipping_total,
            items: d.items.map((line) => ({
                product_id: line.product_id,
                quantity: line.quantity,
                unit_price: blank(line.unit_price)
                    ? (line.list_price ?? '')
                    : toFixed(line.unit_price, 4),
                tax_rate: line.tax_rate,
            })),
        }));
        form.put(update.url(order.id), { preserveScroll: true });
    };

    const title = t('Sipariş #:number düzenle', { number: order.number });

    return (
        <>
            <Head title={title} />

            <Page>
                <PageTitle
                    trail={[
                        { title: t('Satış') },
                        { title: t('Siparişler'), href: index() },
                        {
                            title: `#${order.number}`,
                            href: show(order.id),
                        },
                        { title: t('Düzenle') },
                    ]}
                    title={title}
                    badges={
                        <OrderStatusBadge
                            status={order.status}
                            label={order.status_label}
                        />
                    }
                    description={t(
                        ':customer · :method · Mevcut toplam :total',
                        {
                            customer: order.customer,
                            method: order.payment_method_label,
                            total: order.grand_total_formatted,
                        },
                    )}
                />

                <EntityLayout>
                    <EntityMain>
                        <Alert>
                            <AlertDescription>
                                {t(
                                    'Kaydedince stok yeni içerikle yeniden ayrılır (artan adet için stok denetlenir), toplamlar yeniden hesaplanır ve değişiklik sipariş geçmişine yazılır.',
                                )}{' '}
                                {order.has_debit
                                    ? t(
                                          'Siparişin cari borcu ters kayıtla kapanıp yeni tutarla yeniden yazılır.',
                                      )
                                    : null}{' '}
                                {order.payment_adjustment_label
                                    ? t(
                                          ':label yeni toplama göre yeniden hesaplanır.',
                                          {
                                              label: order.payment_adjustment_label,
                                          },
                                      )
                                    : null}{' '}
                                {campaignLines > 0
                                    ? t(
                                          'Değiştirdiğiniz üründe kampanya indirimi birim fiyata katılır; değişmeyen satırlar olduğu gibi kalır.',
                                      )
                                    : null}
                            </AlertDescription>
                        </Alert>

                        <ProductFinder
                            categories={categories}
                            brands={brands}
                            currency={order.currency_code}
                            money={money}
                            selected={selected}
                            onAdd={addLine}
                            searchUrl={searchUrl}
                        />

                        <LineItemsCard
                            items={data.items}
                            setItems={(items) => setData('items', items)}
                            currencyCode={order.currency_code}
                            editable
                            unpriced={totals.unpriced}
                            money={money}
                            errors={fieldErrors}
                            description={t(
                                "Fiyatlar :currency_code, indirim düşülmüş birim fiyattır: KDV'siz fiyat, KDV'li fiyat ya da satır toplamından biri yeter. Yeni eklenen ürün bayinin fiyatıyla gelir.",
                                { currency_code: order.currency_code },
                            )}
                        />

                        <SectionCard title={t('Kargo, bildirim ve toplam')}>
                            <div className="flex flex-col gap-6">
                                <div className="grid gap-4 md:grid-cols-[14rem_minmax(0,1fr)]">
                                    <Field
                                        data-invalid={Boolean(
                                            errors.shipping_total,
                                        )}
                                    >
                                        <FieldLabel htmlFor="shipping_total">
                                            {t(
                                                'Kargo ücreti (KDV dahil, :currency_code)',
                                                {
                                                    currency_code:
                                                        order.currency_code,
                                                },
                                            )}
                                        </FieldLabel>
                                        <Input
                                            id="shipping_total"
                                            inputMode="decimal"
                                            value={data.shipping_total}
                                            onChange={(e) =>
                                                setData(
                                                    'shipping_total',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={errors.shipping_total}
                                        />
                                    </Field>
                                    <Field data-invalid={Boolean(errors.note)}>
                                        <FieldLabel htmlFor="edit_note">
                                            {t('Not (geçmişe ve e-postaya)')}
                                        </FieldLabel>
                                        <Input
                                            id="edit_note"
                                            maxLength={200}
                                            value={data.note}
                                            placeholder={t(
                                                'Örn. Telefonda konuşulan fiyat güncellemesi.',
                                            )}
                                            onChange={(e) =>
                                                setData('note', e.target.value)
                                            }
                                        />
                                        <InputError message={errors.note} />
                                    </Field>
                                </div>
                                <label className="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        checked={data.notify}
                                        onCheckedChange={(v) =>
                                            setData('notify', v === true)
                                        }
                                    />
                                    {t(
                                        'Bayiye güncel siparişi e-postayla bildir',
                                    )}
                                </label>
                                <div className="ml-auto w-full max-w-sm">
                                    <TotalsList
                                        rows={[
                                            {
                                                label: t(
                                                    'Ara toplam (KDV hariç)',
                                                ),
                                                value: money(totals.subtotal),
                                            },
                                            {
                                                label: t('KDV'),
                                                value: money(totals.tax),
                                            },
                                            {
                                                label: t('Kargo'),
                                                value: isPositive(
                                                    totals.shipping,
                                                )
                                                    ? money(totals.shipping)
                                                    : t('Ücretsiz'),
                                            },
                                        ]}
                                        total={{
                                            label: t('Yeni toplam'),
                                            value: money(totals.total),
                                        }}
                                    />
                                    <InputError message={errors.items} />
                                </div>
                                <FormActions>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        asChild
                                    >
                                        <Link href={show(order.id)}>
                                            <X data-icon="inline-start" />
                                            {t('Vazgeç')}
                                        </Link>
                                    </Button>
                                    <Button
                                        type="button"
                                        disabled={
                                            processing ||
                                            data.items.length === 0
                                        }
                                        onClick={submit}
                                    >
                                        {processing ? (
                                            <Spinner data-icon="inline-start" />
                                        ) : (
                                            <Save data-icon="inline-start" />
                                        )}
                                        {t('Kaydet')}
                                    </Button>
                                </FormActions>
                            </div>
                        </SectionCard>
                    </EntityMain>
                </EntityLayout>
            </Page>
        </>
    );
}

OrderEdit.layout = {
    breadcrumbs: [{ title: t('Siparişler'), href: index() }],
};
