<?php

declare(strict_types=1);

namespace App\Http\Requests\Panel\Shop;

use App\Enums\Shop\ShippingPayer;
use App\Services\Shop\ShopSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateShippingSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Gönderilmezse (eski form, kısmi kayıt) mevcut kural korunur.
        $merge = ['shipping_payer' => $this->input('shipping_payer') ?: ShopSettings::get('shipping_payer')];

        foreach (['shipping_fee', 'free_shipping_threshold', 'default_product_desi'] as $key) {
            $merge[$key] = str_replace(',', '.', (string) ($this->input($key) ?: '0'));
        }

        // Vitrin (ziyaretçi / mağaza müşterisi) kuralı: boş = genel kural.
        foreach (['retail_shipping_payer', 'retail_free_shipping_threshold'] as $key) {
            $merge[$key] = $this->exists($key) ? str_replace(',', '.', trim((string) $this->input($key, ''))) : (string) ShopSettings::get($key);
        }

        $this->merge($merge);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'shipping_payer' => ['required', Rule::enum(ShippingPayer::class)],
            'shipping_fee' => ['required', 'numeric', 'min:0'],
            'free_shipping_threshold' => ['required', 'numeric', 'min:0'],
            'default_product_desi' => ['required', 'numeric', 'min:0', 'max:1000'],
            'retail_shipping_payer' => ['nullable', 'string', Rule::in(['', ...array_column(ShippingPayer::cases(), 'value')])],
            'retail_free_shipping_threshold' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'shipping_payer' => __('kargo ücreti'),
            'shipping_fee' => __('sabit kargo ücreti'),
            'free_shipping_threshold' => __('ücretsiz kargo eşiği'),
            'default_product_desi' => __('varsayılan ürün desisi'),
            'retail_shipping_payer' => __('mağaza müşterileri kargo ücreti'),
            'retail_free_shipping_threshold' => __('mağaza müşterileri ücretsiz kargo eşiği'),
        ];
    }
}
