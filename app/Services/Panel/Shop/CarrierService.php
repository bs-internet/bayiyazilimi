<?php

declare(strict_types=1);

namespace App\Services\Panel\Shop;

use App\Enums\Status;
use App\Events\Shop\CatalogChangedEvent;
use App\Exceptions\Shop\ShopException;
use App\Models\Carrier;
use App\Models\Order;
use App\Models\User;
use App\Services\Support\FileService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Kargo firması CRUD iş kuralları (desi tabloları ShippingService'tedir).
 */
class CarrierService
{
    public function __construct(
        private readonly FileService $files,
        private readonly CatalogService $catalog,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function save(?Carrier $carrier, array $data, ?UploadedFile $logo, bool $removeLogo, User $causer): Carrier
    {
        return DB::transaction(function () use ($carrier, $data, $logo, $removeLogo, $causer) {
            $isNew = $carrier === null;
            $carrier ??= new Carrier;

            // Varsayılan işaret isteğe bağlıdır (yoksa sepette sıradaki ilk aktif firma seçili
            // gelir). Pasif firma varsayılan olamaz: pasifleşince işaret kendiliğinden kalkar.
            // Aktif firma kalmazsa kargo ücreti Kargo Ayarları'ndaki sabit ücrettir.
            $status = $data['status'] ?? Status::Active->value;

            if (($status instanceof Status ? $status : Status::from((string) $status)) === Status::Passive) {
                $data['is_default'] = false;
            }

            $carrier->fill($data);
            $carrier->logo = $this->catalog->handleImage($logo, $removeLogo, $carrier->logo, 'media/carriers', 'carrier');
            $carrier->save();

            if ($carrier->is_default) {
                Carrier::query()->whereKeyNot($carrier->id)->update(['is_default' => false]);
            }

            CatalogChangedEvent::dispatch($carrier, 'carrier', $isNew ? 'created' : 'updated', $isNew ? __(':name kargo firmasını oluşturdu.', ['name' => $carrier->name]) : __(':name kargo firmasını güncelledi.', ['name' => $carrier->name]), $causer);

            return $carrier;
        });
    }

    public function toggleStatus(Carrier $carrier, User $causer): void
    {
        $this->catalog->toggleStatus($carrier, 'carrier', $carrier->name, $causer);

        // Pasifleşen varsayılan firmanın işareti kalkar.
        if ($carrier->status === Status::Passive && $carrier->is_default) {
            $carrier->forceFill(['is_default' => false])->save();
        }
    }

    public function delete(Carrier $carrier, User $causer): void
    {
        if (Order::query()->where('carrier_id', $carrier->id)->exists()) {
            throw new ShopException(__(':name siparişlerde kullanıldığı için silinemez (pasifleştirebilirsiniz).', ['name' => $carrier->name]));
        }

        DB::transaction(function () use ($carrier, $causer) {
            $this->files->deletePublicFile($this->catalog->ownPath($carrier->logo));
            $carrier->delete();

            CatalogChangedEvent::dispatch(null, 'carrier', 'deleted', __(':name kargo firmasını sildi.', ['name' => $carrier->name]), $causer);
        });
    }
}
