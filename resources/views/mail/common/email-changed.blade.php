<x-mail::message>
# {{ __('Merhaba :name,', ['name' => $name]) }}

{{ __('Hesabınızın e-posta adresi değiştirildi. Yeni adres: **:email**', ['email' => $newEmail]) }}

{{ __('Bu işlemi siz yaptıysanız herhangi bir işlem yapmanız gerekmez.') }}

{{ __('Bu işlemi siz yapmadıysanız hesabınız başkasının eline geçmiş olabilir; lütfen hemen destek ekibiyle iletişime geçin.') }}

{{ __('Saygılar,') }}<br>
{{ \App\Support\Branding::name() }}
</x-mail::message>
