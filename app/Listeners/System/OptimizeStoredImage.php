<?php

declare(strict_types=1);

namespace App\Listeners\System;

use App\Events\System\PublicImageStoredEvent;
use App\Services\Support\ImageOptimizer;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Yüklenen görselin WebP kopyalarını kuyrukta üretir (panel beklemez). Kopya
 * üretilemezse asıl dosya kullanılmaya devam eder.
 */
class OptimizeStoredImage implements ShouldQueue
{
    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(private readonly ImageOptimizer $images) {}

    public function handle(PublicImageStoredEvent $event): void
    {
        $this->images->generate($event->path, force: true);
    }
}
