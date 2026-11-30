<?php

declare(strict_types=1);

namespace App\Events\System;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Herkese açık diske bir görsel yazıldı (ürün görseli, kategori / marka görseli,
 * slider …). `path` disk içindeki yoldur. WebP kopyaları bu olayla üretilir.
 */
class PublicImageStoredEvent
{
    use Dispatchable;

    public function __construct(public readonly string $path) {}
}
