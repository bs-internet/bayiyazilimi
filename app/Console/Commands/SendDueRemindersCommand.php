<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Shop\DueReminderService;
use App\Services\Shop\PaymentLinkReminderService;
use Illuminate\Console\Command;

/**
 * Vadesi yaklaşan / geçen borç için bayilere e-posta hatırlatması
 * (Cari Ayarları'nda açıkken) ve yöneticilere ödenmemiş ödeme bağlantıları
 * özeti. Her gün çalışır (routes/console.php).
 */
final class SendDueRemindersCommand extends Command
{
    protected $signature = 'shop:send-due-reminders';

    protected $description = 'Vadesi yaklaşan ve geçen cari borçlar için bayilere, ödenmemiş ödeme bağlantıları için yöneticilere e-posta hatırlatması gönderir.';

    public function handle(DueReminderService $reminders, PaymentLinkReminderService $links): int
    {
        $result = $reminders->run();

        $this->info(__(':count bayiye vade hatırlatması gönderildi.', ['count' => $result['dealers']]));

        if ($result['digest']) {
            $this->info(__('Yöneticilere günlük vade özeti gönderildi.'));
        }

        if (($count = $links->run()) > 0) {
            $this->info(__('Yöneticilere :count ödenmemiş ödeme bağlantısı hatırlatıldı.', ['count' => $count]));
        }

        return self::SUCCESS;
    }
}
