<?php

declare(strict_types=1);

namespace App\Mail\Auth;

use App\Support\Branding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Hesabın e-posta adresi değiştirildiğinde ESKİ adrese giden uyarı: işlem sahibinden
 * habersiz yapıldıysa (ele geçirilmiş oturum) hesap sahibi durumu buradan öğrenir.
 */
class EmailChangedMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $name,
        public readonly string $newEmail,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __(':app — E-posta Adresiniz Değiştirildi', ['app' => Branding::name()]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.common.email-changed',
            with: [
                'name' => $this->name,
                'newEmail' => self::mask($this->newEmail),
            ],
        );
    }

    /** Yeni adres eski adrese açıkça yazılmaz: a***@ornek.com */
    public static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'***@'.$domain;
    }
}
