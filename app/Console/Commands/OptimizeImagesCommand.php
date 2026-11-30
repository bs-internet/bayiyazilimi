<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Support\FileService;
use App\Services\Support\ImageOptimizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Herkese açık diskteki görsellerin WebP kopyalarını üretir (yüklemeden önceki
 * görseller için; yeni yüklemeler kuyrukta kendiliğinden çevrilir). Asıllara
 * dokunulmaz; kopyası güncel olan görsel atlanır, komut yeniden çalıştırılabilir.
 */
final class OptimizeImagesCommand extends Command
{
    protected $signature = 'media:optimize
        {--path=media : Herkese açık disk içinde taranacak klasör}
        {--limit=0 : En fazla kaç görsel işlensin (0 = hepsi)}
        {--force : Güncel kopyaları da yeniden üret}';

    protected $description = 'Görsellerin WebP kopyalarını (400, 800 px ve en fazla 2000 px) üretir.';

    public function handle(ImageOptimizer $images): int
    {
        $disk = Storage::disk(FileService::PUBLIC_DISK);
        $files = array_values(array_filter($disk->allFiles((string) $this->option('path')), ImageOptimizer::supports(...)));
        $limit = max(0, (int) $this->option('limit'));
        $files = $limit > 0 ? array_slice($files, 0, $limit) : $files;

        $processed = 0;
        $skipped = 0;
        $failed = 0;
        $before = 0;
        $after = 0;

        $bar = $this->output->createProgressBar(count($files));

        foreach ($files as $path) {
            try {
                if ($images->generate($path, force: (bool) $this->option('force')) > 0) {
                    $processed++;
                    $before += (int) $disk->size($path);
                    $max = ImageOptimizer::variantPath($path, 'max');
                    $after += $disk->exists($max) ? (int) $disk->size($max) : (int) $disk->size($path);
                } else {
                    $skipped++;
                }
            } catch (Throwable $e) {
                $failed++;
                $this->newLine();
                $this->warn($path.': '.$e->getMessage());
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->info("Çevrilen: {$processed} · atlanan (güncel / uygun değil): {$skipped} · hata: {$failed}");

        if ($processed > 0) {
            $this->info(sprintf('Ürün sayfası boyutu: %.1f MB → %.1f MB (asıllar yerinde).', $before / 1048576, $after / 1048576));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
