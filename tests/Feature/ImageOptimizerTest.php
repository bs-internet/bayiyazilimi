<?php

declare(strict_types=1);

use App\Enums\Status;
use App\Models\Account;
use App\Models\Currency;
use App\Models\Product;
use App\Services\Support\FileService;
use App\Services\Support\ImageOptimizer;
use App\Services\Support\MediaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Görsellerin WebP kopyaları: yüklenince üretilir (kuyruk testte sync), asıl dosya
 * yerinde kalır, ekran adresleri uygun kopyayı, dışa aktarım asıl dosyayı kullanır.
 */
beforeEach(function () {
    Storage::fake(FileService::PUBLIC_DISK);
    $this->disk = Storage::disk(FileService::PUBLIC_DISK);
});

it('creates 400, 800 and max WebP copies when a public image is uploaded and keeps the original', function () {
    $path = app(FileService::class)->storePublicImage(UploadedFile::fake()->image('foto.jpg', 2600, 1300), 'media/products/abc');
    $original = $this->disk->get($path);

    foreach ([400, 800, 'max'] as $size) {
        $variant = ImageOptimizer::variantPath($path, $size);
        $this->disk->assertExists($variant);
        expect(getimagesizefromstring($this->disk->get($variant))[2])->toBe(IMAGETYPE_WEBP);
    }

    expect(getimagesizefromstring($this->disk->get(ImageOptimizer::variantPath($path, 400)))[0])->toBe(400)
        ->and(getimagesizefromstring($this->disk->get(ImageOptimizer::variantPath($path, 'max')))[0])->toBe(2000)
        ->and(ImageOptimizer::variantPath($path, 800))->toStartWith('media/products/abc/_webp/')
        ->and($this->disk->get($path))->toBe($original);
});

it('serves the smallest copy that fits and falls back to the original', function () {
    $images = app(ImageOptimizer::class);
    $path = 'media/products/abc/eski.jpg';
    $this->disk->put($path, UploadedFile::fake()->image('eski.jpg', 1200, 900)->getContent());

    // Kopya yokken asıl dosya.
    expect($images->url($path, 400))->toEndWith('/eski.jpg');

    $images->generate($path);

    expect($images->url($path, 400))->toEndWith('eski.jpg.400.webp')
        ->and($images->url($path, 500))->toEndWith('eski.jpg.800.webp')
        ->and($images->url($path, 900))->toEndWith('eski.jpg.max.webp')
        ->and($images->url($path))->toEndWith('eski.jpg.max.webp');
});

it('does not upscale small images', function () {
    $images = app(ImageOptimizer::class);
    $path = 'media/products/abc/kucuk.png';
    $this->disk->put($path, UploadedFile::fake()->image('kucuk.png', 300, 300)->getContent());

    $images->generate($path);

    $this->disk->assertMissing(ImageOptimizer::variantPath($path, 400));
    $this->disk->assertMissing(ImageOptimizer::variantPath($path, 800));
    expect($images->url($path, 400))->not->toContain('.400.webp');
});

it('keeps PNG transparency in the WebP copy', function () {
    $image = imagecreatetruecolor(1000, 500);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagefilledrectangle($image, 400, 100, 600, 400, imagecolorallocate($image, 200, 30, 30));
    ob_start();
    imagepng($image);
    $path = 'media/sliders/seffaf.png';
    $this->disk->put($path, (string) ob_get_clean());

    app(ImageOptimizer::class)->generate($path);

    $copy = imagecreatefromstring($this->disk->get(ImageOptimizer::variantPath($path, 400)));
    expect((imagecolorat($copy, 5, 5) >> 24) & 0x7F)->toBeGreaterThan(100);
});

it('removes the copies together with the original', function () {
    $account = Account::factory()->create();
    $media = app(MediaService::class)->attach($account, UploadedFile::fake()->image('foto.jpg', 1600, 1200), 'gallery', private: false);

    $this->disk->assertExists(ImageOptimizer::variantPath($media->path, 800));

    app(MediaService::class)->detach($media);

    $this->disk->assertMissing($media->path);
    $this->disk->assertMissing(ImageOptimizer::variantPath($media->path, 800));
    $this->disk->assertMissing(ImageOptimizer::variantPath($media->path, 'max'));
});

it('uses WebP copies on screen but the original for exports', function () {
    $product = Product::create([
        'sku' => 'IMG-1', 'name' => 'Görselli Ürün', 'slug' => 'gorselli-urun', 'price' => 100,
        'currency_id' => Currency::query()->where('code', 'TRY')->value('id'), 'tax_rate' => 20, 'status' => Status::Active,
    ]);
    $media = app(MediaService::class)->attach($product, UploadedFile::fake()->image('urun.jpg', 1800, 1800), Product::IMAGE_COLLECTION, private: false);
    $product->load('images');

    expect($product->coverUrl())->toEndWith('.800.webp')
        ->and($product->coverUrl(400))->toEndWith('.400.webp')
        ->and($product->imageUrls()[0])->toEndWith('.max.webp')
        ->and($media->url())->toEndWith('.jpg');
});

it('converts existing images from the command and skips up-to-date ones on the next run', function () {
    $this->disk->put('media/products/a/1.jpg', UploadedFile::fake()->image('1.jpg', 1000, 800)->getContent());
    $this->disk->put('media/products/b/2.png', UploadedFile::fake()->image('2.png', 900, 900)->getContent());
    $this->disk->put('media/products/b/belge.pdf', '%PDF-1.4');

    $this->artisan('media:optimize')->expectsOutputToContain('Çevrilen: 2')->assertSuccessful();

    $this->disk->assertExists(ImageOptimizer::variantPath('media/products/a/1.jpg', 800));
    $this->disk->assertExists(ImageOptimizer::variantPath('media/products/b/2.png', 400));

    $this->artisan('media:optimize')->expectsOutputToContain('Çevrilen: 0')->assertSuccessful();
});
