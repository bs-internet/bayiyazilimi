import { Form, Head } from '@inertiajs/react';
import { Bot, Check, Copy, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

import { ConfirmDelete } from '@/components/confirm-delete';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDate, formatDateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { destroy, index, store } from '@/routes/app/account/assistant';
import type { Option } from '@/types';

type TokenRow = {
    id: string;
    name: string;
    abilities: string[];
    last_used_at: string | null;
    expires_at: string | null;
    created_at: string | null;
};

type Props = {
    tokens: TokenRow[];
    abilities: Option<string>[];
    /** Yeni oluşturulan anahtar (yalnız oluşturma sonrası bir kez gelir). */
    plainToken: string | null;
    mcpUrl: string;
};

function CopyField({ value }: { value: string }) {
    const [copied, setCopied] = useState(false);

    return (
        <div className="flex flex-col gap-2 sm:flex-row">
            <Input
                readOnly
                value={value}
                className="font-mono text-xs"
                onFocus={(event) => event.currentTarget.select()}
            />
            <Button
                type="button"
                variant="outline"
                onClick={() => {
                    void navigator.clipboard?.writeText(value).then(() => {
                        setCopied(true);
                        window.setTimeout(() => setCopied(false), 2000);
                    });
                }}
            >
                {copied ? <Check /> : <Copy />}
                {copied ? t('Kopyalandı') : t('Kopyala')}
            </Button>
        </div>
    );
}

export default function Assistant({
    tokens,
    abilities,
    plainToken,
    mcpUrl,
}: Props) {
    return (
        <>
            <Head title={t('Yapay Zekâ Asistanı')} />

            <div className="flex flex-col gap-8">
                <div className="space-y-2">
                    <h2 className="text-base font-medium">
                        {t('Yapay Zekâ Asistanı')}
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Claude, ChatGPT gibi bir asistanı hesabınıza bağlayın: "B-120 kaç lira, stokta var mı?", "bakiyem ne kadar?", "geçen ayki siparişlerim" diye sorun. Asistan yalnız sizin hesabınızı görür ve sipariş vermez; istediğiniz ürünlerle kayıtlı sepet hazırlar, siparişi Kayıtlı Sepetler\'den siz tamamlarsınız.',
                        )}
                    </p>
                    <p className="text-sm">
                        {t('MCP adresi:')}{' '}
                        <code className="rounded bg-muted px-1.5 py-0.5 text-xs">
                            {mcpUrl}
                        </code>
                    </p>
                </div>

                {plainToken && (
                    <Alert className="border-primary/30 bg-primary/5">
                        <Bot />
                        <AlertTitle>{t('Yeni asistan anahtarınız')}</AlertTitle>
                        <AlertDescription className="space-y-3">
                            <p>
                                {t(
                                    'Anahtarı şimdi kopyalayın; bu sayfadan ayrıldığınızda bir daha gösterilmez.',
                                )}
                            </p>
                            <CopyField value={plainToken} />
                            <p>{t('Claude Code için:')}</p>
                            <CopyField
                                value={`claude mcp add --transport http bayi ${mcpUrl} --header "Authorization: Bearer ${plainToken}"`}
                            />
                        </AlertDescription>
                    </Alert>
                )}

                <section className="space-y-4">
                    <h3 className="text-sm font-medium">{t('Yeni anahtar')}</h3>
                    <Form
                        {...store.form()}
                        resetOnSuccess
                        className="max-w-xl space-y-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <div className="space-y-2">
                                    <Label htmlFor="name">{t('Ad')}</Label>
                                    <Input
                                        id="name"
                                        name="name"
                                        maxLength={80}
                                        required
                                        placeholder={t('Ör. Claude (telefon)')}
                                    />
                                    <InputError message={errors.name} />
                                </div>
                                <div className="space-y-2">
                                    <Label>
                                        {t('Asistan neler yapabilsin?')}
                                    </Label>
                                    {abilities.map((ability) => (
                                        <label
                                            key={ability.value}
                                            className="flex items-center gap-2 text-sm"
                                        >
                                            <Checkbox
                                                name="abilities[]"
                                                value={ability.value}
                                                defaultChecked
                                            />
                                            {ability.label}
                                        </label>
                                    ))}
                                    <InputError message={errors.abilities} />
                                </div>
                                <Button type="submit" disabled={processing}>
                                    <Plus />
                                    {t('Anahtar oluştur')}
                                </Button>
                            </>
                        )}
                    </Form>
                </section>

                <section className="space-y-4">
                    <h3 className="text-sm font-medium">{t('Anahtarlarım')}</h3>
                    {tokens.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t('Henüz anahtar yok.')}
                        </p>
                    ) : (
                        <div className="divide-y rounded-lg border">
                            {tokens.map((token) => (
                                <div
                                    key={token.id}
                                    className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="space-y-1">
                                        <p className="font-medium">
                                            {token.name}
                                        </p>
                                        <div className="flex flex-wrap gap-1">
                                            {token.abilities.map((label) => (
                                                <Badge
                                                    key={label}
                                                    variant="outline"
                                                >
                                                    {label}
                                                </Badge>
                                            ))}
                                        </div>
                                        <p className="text-xs text-muted-foreground">
                                            {token.last_used_at
                                                ? t('Son kullanım: :date', {
                                                      date: formatDateTime(
                                                          token.last_used_at,
                                                      ),
                                                  })
                                                : t('Hiç kullanılmadı')}
                                            {token.expires_at &&
                                                ` · ${t('Geçerlilik sonu: :date', { date: formatDate(token.expires_at) })}`}
                                        </p>
                                    </div>
                                    <ConfirmDelete
                                        action={destroy(token.id)}
                                        title={t('Anahtar iptal edilsin mi?')}
                                        description={t(
                                            ':name anahtarını kullanan asistan hemen erişimini kaybeder. Bu işlem geri alınamaz.',
                                            { name: token.name },
                                        )}
                                        confirmLabel={t('İptal et')}
                                    >
                                        <Button size="sm" variant="outline">
                                            <Trash2 />
                                            {t('İptal et')}
                                        </Button>
                                    </ConfirmDelete>
                                </div>
                            ))}
                        </div>
                    )}
                </section>
            </div>
        </>
    );
}

Assistant.layout = {
    breadcrumbs: [{ title: t('Yapay Zekâ Asistanı'), href: index() }],
};
