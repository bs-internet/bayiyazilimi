<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bayiye kartla ödeme bağlantısının son gönderildiği an: ödenmeyen bağlantı
 * yöneticilere sabah özetinde hatırlatılır (PaymentLinkReminderService).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('payment_link_sent_at')->nullable()->after('invoiced_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['payment_link_sent_at']);
            $table->dropColumn('payment_link_sent_at');
        });
    }
};
