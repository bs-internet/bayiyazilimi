<x-mail::message>
# {{ __('Siparişiniz güncellendi') }}

{{ __('Merhaba :customer_name,', ['customer_name' => $order->customer_name]) }}

{{ __('**:number** numaralı siparişinizin içeriği güncellendi. Güncel sipariş:', ['number' => $order->number]) }}

<x-mail::table>
| {{ __('Ürün') }} | {{ __('Adet') }} | {{ __('Tutar') }} |
|:--|:-:|--:|
@foreach ($items as $item)
| {{ $item->name }} | {{ $item->quantity }} | {{ \App\Support\Money::formatIn($item->line_total, $order->currency_code) }} |
@endforeach
</x-mail::table>

{{ __('**Genel toplam:** :total', ['total' => \App\Support\Money::formatIn($order->grand_total, $order->currency_code)]) }}

@if ($note)
{{ $note }}
@endif

<x-mail::button :url="$order->customerUrl()">
{{ __('Siparişi Görüntüle') }}
</x-mail::button>

{{ __('Saygılarımızla,') }}<br>
{{ \App\Services\Shop\ShopSettings::get('store_name') }}
</x-mail::message>
