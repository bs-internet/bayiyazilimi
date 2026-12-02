<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel\Shop;

use App\Enums\Shop\ChequeStatus;
use App\Events\Shop\CatalogChangedEvent;
use App\Http\Controllers\Controller;
use App\Models\Cheque;
use App\Services\Shop\ShopSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Satış ve Ödeme › Cari Ayarları: vade uyarısı ve e-posta hatırlatması, ödeme
 * bağlantısı hatırlatması, bayiye kredi limiti gösterimi ve çek / senet portföyü
 * (varsayılan kapalı). Ödeme yöntemlerinin en düşük tutarı Satış Ayarları'ndadır.
 */
class LedgerSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('panel/shop/sales/ledger/index', [
            'dueWarningDays' => ShopSettings::int('due_warning_days'),
            'chequesEnabled' => ShopSettings::bool('cheques_enabled'),
            'chequeWarningDays' => ShopSettings::int('cheque_warning_days'),
            'upcomingRemindersEnabled' => ShopSettings::bool('due_reminder_upcoming_enabled'),
            'overdueRemindersEnabled' => ShopSettings::bool('due_reminder_overdue_enabled'),
            'upcomingAdminEnabled' => ShopSettings::bool('due_reminder_upcoming_admin'),
            'overdueAdminEnabled' => ShopSettings::bool('due_reminder_overdue_admin'),
            'overdueReminderRepeatDays' => ShopSettings::int('overdue_reminder_repeat_days'),
            'paymentLinkReminderDays' => ShopSettings::int('payment_link_reminder_days'),
            'showCreditLimit' => ShopSettings::bool('show_credit_limit'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'due_warning_days' => ['required', 'integer', 'min:0', 'max:365'],
            'cheque_warning_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'overdue_reminder_repeat_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'payment_link_reminder_days' => ['nullable', 'integer', 'min:0', 'max:60'],
        ], [], ['payment_link_reminder_days' => __('ödeme bağlantısı hatırlatma süresi'), 'due_warning_days' => __('vade uyarı süresi'), 'cheque_warning_days' => __('çek / senet uyarı süresi'), 'overdue_reminder_repeat_days' => __('hatırlatma aralığı')]);

        // Portföyde (tahsil edilmemiş) çek / senet varken özellik kapatılamaz: kapanınca
        // portföy ekranı gizlenir ve bu evraklar yönetilemez hale gelir.
        if (ShopSettings::bool('cheques_enabled') && ! $request->boolean('cheques_enabled')
            && Cheque::query()->withoutGlobalScopes()->whereIn('status', ChequeStatus::atRisk())->exists()) {
            throw ValidationException::withMessages([
                'cheques_enabled' => __('Portföyde tahsil edilmemiş çek / senet varken bu özellik kapatılamaz; önce tahsil, iade ya da karşılıksız olarak sonuçlandırın.'),
            ]);
        }

        ShopSettings::save([
            'due_warning_days' => (string) (int) $data['due_warning_days'],
            'cheques_enabled' => $request->boolean('cheques_enabled'),
            'cheque_warning_days' => (string) (int) ($data['cheque_warning_days'] ?? ShopSettings::int('cheque_warning_days')),
            'due_reminder_upcoming_enabled' => $request->boolean('due_reminder_upcoming_enabled'),
            'due_reminder_overdue_enabled' => $request->boolean('due_reminder_overdue_enabled'),
            'due_reminder_upcoming_admin' => $request->boolean('due_reminder_upcoming_admin'),
            'due_reminder_overdue_admin' => $request->boolean('due_reminder_overdue_admin'),
            'overdue_reminder_repeat_days' => (string) (int) ($data['overdue_reminder_repeat_days'] ?? ShopSettings::int('overdue_reminder_repeat_days')),
            'payment_link_reminder_days' => (string) (int) ($data['payment_link_reminder_days'] ?? ShopSettings::int('payment_link_reminder_days')),
            'show_credit_limit' => $request->boolean('show_credit_limit'),
        ]);

        CatalogChangedEvent::dispatch(null, 'settings', 'updated', __('cari ayarlarını güncelledi.'), $request->user());

        return back()->with('toast', ['type' => 'success', 'message' => __('Cari ayarları kaydedildi.')]);
    }
}
