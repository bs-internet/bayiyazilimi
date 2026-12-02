<x-mail::message>
@if ($order !== null)
# {{ __('Siparişe uygulanamayan ödeme: :number', ['number' => $order->number]) }}

{{ __('**Müşteri:** :customer_name', ['customer_name' => $order->customer_name]) }}<br>
@else
# {{ __('Siparişi oluşturulamayan kart ödemesi: :reference', ['reference' => $payment->merchant_oid]) }}

@endif
{{ __('**Tutar:** :amount :currency', ['amount' => \App\Support\Money::number($payment->amount), 'currency' => $payment->currency_code]) }}<br>
{{ __('**Ödeme referansı:** :reference', ['reference' => $payment->merchant_oid]) }}<br>
{{ __('**Neden:** :reason', ['reason' => $reason]) }}<br>
@if ($order !== null)
{{ __('**Sipariş durumu:** :status', ['status' => $order->status->label()]) }}
@endif

@if (($order?->account_id ?? $payment->account_id) !== null)
{{ __('Tutar müşterinin carisine alacak olarak işlendi. Siparişi yeniden açabilir ya da ödemeyi iade edebilirsiniz.') }}
@else
{{ __('Müşterinin cari hesabı olmadığı için tutar müşteriye iade edilmelidir.') }}
@endif

<x-mail::button :url="$order !== null ? route('panel.shop.orders.show', $order->id) : route('panel.shop.ledger.collections')">
{{ __('Panelde Aç') }}
</x-mail::button>
</x-mail::message>
