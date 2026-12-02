import { Form } from '@inertiajs/react';
import { Save } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';

import { ShippingTermsFields } from '@/components/shop/shipping-terms-fields';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { t } from '@/lib/i18n';
import type { Option, ShippingTermsValues } from '@/types';
import type { RouteFormDefinition } from '@/wayfinder';

/**
 * Bayi grubunun ya da bayinin kargo kuralını (kim öder, ücretsiz kargo eşiği)
 * Kargo Yönetimi ekranlarından düzenleyen pencere.
 */
export function ShippingRuleDialog({
    title,
    description,
    values,
    options,
    override = false,
    form,
    trigger,
}: {
    title: string;
    description: string;
    values: ShippingTermsValues | null;
    options: Option<string>[];
    /** Bayi: boş alan gruptan gelir. */
    override?: boolean;
    form: RouteFormDefinition<'post'>;
    trigger: ReactNode;
}) {
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                <Form
                    {...form}
                    options={{ preserveScroll: true, preserveState: true }}
                    onSuccess={() => setOpen(false)}
                    className="flex flex-col gap-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <ShippingTermsFields
                                values={values}
                                options={options}
                                override={override}
                                errors={errors}
                            />
                            <DialogFooter>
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
