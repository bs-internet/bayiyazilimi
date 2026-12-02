<?php

declare(strict_types=1);

namespace App\Support\Security;

/**
 * Sunucunun dışarıya istek attığı, kullanıcıdan gelen adresler (webhook, ürün
 * görseli) için SSRF koruması. Adın IPv4 (A) ve IPv6 (AAAA) kayıtlarının
 * hepsi herkese açık olmalı; çözülemeyen ad reddedilir. İstek, denetlenen IP'ye
 * sabitlenir (`CURLOPT_RESOLVE`): denetim ile bağlantı arasında DNS yanıtı
 * değiştirilerek iç ağa gidilemez.
 */
final class PublicUrl
{
    /** @var array<string, list<string>>|null testte ad → IP eşlemesi (DNS'e gidilmez) */
    private static ?array $fake = null;

    /**
     * Testler için: verilen adlar bu IP'lere çözülür, diğerleri çözülemez.
     *
     * @param  array<string, string|list<string>>  $hosts
     */
    public static function fake(array $hosts): void
    {
        self::$fake = array_map(fn ($ips) => (array) $ips, array_change_key_case($hosts));
    }

    /**
     * Adresin bağlanılacak herkese açık IP'si; açık değilse ya da çözülemezse null.
     */
    public static function resolve(string $url): ?string
    {
        $host = self::host($url);

        if ($host === '') {
            return null;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : self::lookup($host);

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (! self::isPublicIp($address)) {
                return null;
            }
        }

        return $addresses[0];
    }

    public static function isPublic(string $url): bool
    {
        return self::resolve($url) !== null;
    }

    /**
     * Guzzle seçenekleri: bağlantı denetlenen IP'ye sabitlenir. Adres açık değilse null.
     *
     * @return array<string, mixed>|null
     */
    public static function pinnedOptions(string $url): ?array
    {
        $ip = self::resolve($url);

        if ($ip === null) {
            return null;
        }

        $host = self::host($url);

        if (filter_var($host, FILTER_VALIDATE_IP) !== false || ! defined('CURLOPT_RESOLVE')) {
            return [];
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: ($scheme === 'http' ? 80 : 443));
        $address = str_contains($ip, ':') ? '['.$ip.']' : $ip;

        return ['curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.$address]]];
    }

    public static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function host(string $url): string
    {
        return strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
    }

    /** @return list<string> A ve AAAA kayıtları */
    private static function lookup(string $host): array
    {
        if (self::$fake !== null) {
            return array_values(self::$fake[$host] ?? []);
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $addresses = [];

        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($ip) && $ip !== '') {
                $addresses[] = $ip;
            }
        }

        // dns_get_record bazı ortamlarda (hosts dosyası, CNAME zinciri) boş dönebilir.
        if ($addresses === []) {
            $addresses = gethostbynamel($host) ?: [];
        }

        return array_values(array_unique($addresses));
    }
}
