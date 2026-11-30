<?php

declare(strict_types=1);

namespace App\Services\Support;

use GdImage;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Herkese açık görsellerin WebP kopyaları. Asıl dosyaya dokunulmaz (adresi, dışa
 * aktarımlar ve pazaryerleri onu kullanmaya devam eder); kopyalar aynı klasörün
 * `_webp/` alt klasörüne yazılır:
 *
 *     media/products/abc/1-foto.jpg
 *     media/products/abc/_webp/1-foto.jpg.400.webp   (kart / liste)
 *     media/products/abc/_webp/1-foto.jpg.800.webp   (ürün kartı, kategori)
 *     media/products/abc/_webp/1-foto.jpg.max.webp   (en fazla 2000 px, ürün sayfası)
 *
 * Asıldan büyük kopya üretilmez (küçük görselin 800'lük kopyası yoktur); WebP asıldan
 * büyük çıkarsa `max` yazılmaz. `url()` istenen genişliğe uyan en küçük kopyayı, hiçbiri
 * yoksa asıl dosyayı verir: kopyalar üretilmeden önce de her şey çalışır.
 */
class ImageOptimizer
{
    public const DIRECTORY = '_webp';

    /** Küçük kopyaların genişlikleri (px). */
    public const SIZES = [400, 800];

    /** `max` kopyanın en büyük kenarı (px). */
    public const MAX_EDGE = 2000;

    public const QUALITY = 82;

    /** Bundan büyük görseller (piksel) bellek için atlanır. */
    public const MAX_PIXELS = 40_000_000;

    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /** @var array<string, bool> istek boyunca dosya var mı önbelleği */
    private array $exists = [];

    public static function supports(?string $path): bool
    {
        return is_string($path) && $path !== '' && ! str_contains($path, '/'.self::DIRECTORY.'/')
            && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /**
     * Kopyanın yolu; `$size` genişlik ya da `max`.
     */
    public static function variantPath(string $path, int|string $size): string
    {
        $directory = pathinfo($path, PATHINFO_DIRNAME);
        $prefix = $directory === '.' || $directory === '' ? '' : $directory.'/';

        return $prefix.self::DIRECTORY.'/'.basename($path).'.'.$size.'.webp';
    }

    /**
     * İstenen genişliğe (0 = en büyük) uygun kopyanın adresi; kopya yoksa asıl dosyanın.
     */
    public function url(?string $path, int $width = 0, string $disk = FileService::PUBLIC_DISK): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $storage = Storage::disk($disk);

        if (! self::supports($path)) {
            return $storage->url($path);
        }

        foreach ($this->candidates($width) as $size) {
            $variant = self::variantPath($path, $size);

            if ($this->exists[$disk.':'.$variant] ??= $storage->exists($variant)) {
                return $storage->url($variant);
            }
        }

        return $storage->url($path);
    }

    /**
     * Kopyaları üretir. Asıldan yeni kopyalar `force` olmadan yeniden üretilmez.
     *
     * @return int yazılan kopya sayısı
     */
    public function generate(string $path, string $disk = FileService::PUBLIC_DISK, bool $force = false): int
    {
        if (! self::supports($path)) {
            return 0;
        }

        $storage = Storage::disk($disk);
        $source = $storage->path($path);

        if (! is_file($source)) {
            return 0;
        }

        $info = @getimagesize($source);

        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            return 0;
        }

        $maxPath = self::variantPath($path, 'max');

        if (! $force && is_file($storage->path($maxPath)) && filemtime($storage->path($maxPath)) >= filemtime($source)) {
            return 0;
        }

        // Ham görüntü genişlik × yükseklik × 4 bayt; kopyalar için pay bırakılır.
        self::ensureMemory($info[0] * $info[1] * 4 * 3);

        $image = $this->load($source, $info[2]);

        if ($image === null) {
            return 0;
        }

        $this->delete($path, $disk);
        $written = 0;
        $width = imagesx($image);
        $height = imagesy($image);
        $originalBytes = (int) filesize($source);

        $scale = min(1, self::MAX_EDGE / max($width, $height));
        $max = $this->encode($scale < 1 ? $this->resize($image, (int) round($width * $scale)) : $image);

        if ($max !== null && strlen($max) < $originalBytes) {
            $storage->put($maxPath, $max);
            $written++;
        }

        foreach (self::SIZES as $size) {
            if ($width <= $size) {
                continue;
            }

            $data = $this->encode($this->resize($image, $size));

            if ($data !== null) {
                $storage->put(self::variantPath($path, $size), $data);
                $written++;
            }
        }

        $this->exists = [];

        return $written;
    }

    /** Kopyaları siler (asıl dosya silinirken ya da değişince). */
    public function delete(?string $path, string $disk = FileService::PUBLIC_DISK): void
    {
        if (! self::supports($path)) {
            return;
        }

        $storage = Storage::disk($disk);
        $storage->delete(array_map(fn (int|string $size) => self::variantPath((string) $path, $size), [...self::SIZES, 'max']));
        $this->exists = [];
    }

    /**
     * Denenecek kopyalar: istenen genişliği karşılayan en küçük küçük kopya, sonra `max`.
     *
     * @return list<int|string>
     */
    private function candidates(int $width): array
    {
        $sizes = $width > 0 ? array_values(array_filter(self::SIZES, fn (int $size) => $size >= $width)) : [];

        return [...$sizes, 'max'];
    }

    private function load(string $source, int $type): ?GdImage
    {
        try {
            $image = match ($type) {
                IMAGETYPE_JPEG => @imagecreatefromjpeg($source),
                IMAGETYPE_PNG => @imagecreatefrompng($source),
                IMAGETYPE_WEBP => @imagecreatefromwebp($source),
                default => false,
            };
        } catch (Throwable) {
            return null;
        }

        if (! $image instanceof GdImage) {
            return null;
        }

        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $type === IMAGETYPE_JPEG ? $this->orient($image, $source) : $image;
    }

    /** Telefon fotoğraflarındaki EXIF yönü (dik çekilmiş fotoğraf yan durmasın). */
    private function orient(GdImage $image, string $source): GdImage
    {
        $orientation = function_exists('exif_read_data') ? (int) (@exif_read_data($source)['Orientation'] ?? 1) : 1;

        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    private function resize(GdImage $image, int $width): GdImage
    {
        $scaled = imagescale($image, max(1, $width), -1, IMG_BICUBIC);

        if (! $scaled instanceof GdImage) {
            return $image;
        }

        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);

        return $scaled;
    }

    private function encode(GdImage $image): ?string
    {
        ob_start();
        $ok = imagewebp($image, null, self::QUALITY);
        $data = (string) ob_get_clean();

        return $ok && $data !== '' ? $data : null;
    }

    private static function ensureMemory(int $bytes): void
    {
        $limit = ini_get('memory_limit');

        if ($limit === false || $limit === '-1') {
            return;
        }

        $current = self::bytes($limit);
        $needed = memory_get_usage() + $bytes;

        if ($needed > $current) {
            @ini_set('memory_limit', (string) min(max($needed, $current), 1024 * 1024 * 1024));
        }
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
