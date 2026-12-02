<x-mail::message>
# {{ __('Ödenmemiş ödeme bağlantıları') }}

{{ __('Kartla ödeme bağlantısı gönderilmiş ama henüz ödenmemiş siparişler (:date):', ['date' => now()->format('d.m.Y')]) }}

<x-mail::table>
| {{ __('Sipariş') }} | {{ __('Bayi') }} | {{ __('Açık tutar') }} | {{ __('Gönderileli') }} |
| :-- | :-- | --: | --: |
@foreach ($rows as $row)
| [{{ $row['number'] }}]({{ route('panel.shop.orders.show', $row['order_id']) }}) | {{ str_replace('|', '/', $row['account']) }} | {{ $row['amount'] }} | {{ __(':days gün', ['days' => $row['days']]) }} |
@endforeach
</x-mail::table>

{{ __('Bu e-postayı Cari Ayarları › Ödenmemiş ödeme bağlantısı hatırlatması alanına 0 yazarak kapatabilirsiniz.') }}
</x-mail::message>
