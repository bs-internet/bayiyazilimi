<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kargo kuralları: bayi grubuna ve bayiye özel "kargoyu kim öder" ve ücretsiz kargo
 * eşiği (boş = gruptan / genel ayardan); siparişte o anki ödeyen (alıcı ödemeli
 * siparişte kargo toplamına eklenmez, ekranda "Alıcı ödemeli" yazar).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['dealer_groups' => 'allowed_payment_methods', 'accounts' => 'allowed_payment_methods'] as $table => $after) {
            Schema::table($table, function (Blueprint $table) use ($after) {
                $table->string('shipping_payer', 10)->nullable()->after($after);
                $table->decimal('free_shipping_threshold', 15, 2)->nullable()->after('shipping_payer');
            });
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->string('shipping_payer', 10)->default('buyer')->after('shipping_total');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('shipping_payer'));

        foreach (['dealer_groups', 'accounts'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->dropColumn(['shipping_payer', 'free_shipping_threshold']));
        }
    }
};
