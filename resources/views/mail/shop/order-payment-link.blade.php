<x-mail::message>
# {{ __('Siparişiniz için ödeme bağlantısı') }}

{{ __('Merhaba :customer_name,', ['customer_name' => $order->customer_name]) }}

{{ __('**:number** numaralı siparişinizin **:amount** tutarındaki ödemesini kartla yapabilirsiniz. Bağlantı sizi bayi panelinizdeki siparişe götürür; kart bilgilerinizi bankanın güvenli ödeme sayfasında (3D Secure) kendiniz girersiniz.', ['number' => $order->number, 'amount' => $formattedAmount]) }}

<x-mail::button :url="$payUrl">
{{ __('Kartla Öde') }}
</x-mail::button>

{{ __('Kart bilgilerinizi e-posta ya da telefonla kimseyle paylaşmayın.') }}

{{ __('Saygılarımızla,') }}<br>
{{ \App\Services\Shop\ShopSettings::get('store_name') }}
</x-mail::message>
