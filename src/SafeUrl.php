<?php

namespace ElChoco\FeedRelay;

class SafeUrl
{
    public static function normalize(string $url): string
    {
        if (strlen($url) > 2000 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) throw new RelayException('invalid_url');
        $p = parse_url($url);
        if ($p && isset($p['scheme'])) $p['scheme'] = strtolower($p['scheme']);
        if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)
            || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])
            || !isset($p['host']) || (isset($p['port']) && $p['port'] !== (($p['scheme'] === 'https') ? 443 : 80))) throw new RelayException('invalid_url');
        return $p['scheme'].substr($url, strpos($url, ':'));
    }

    public static function publicIp(string $ip): bool
    {
        if (str_contains($ip, ':') && !str_starts_with(strtolower($ip), '2') && !str_starts_with(strtolower($ip), '3')) return false;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && (int) explode('.', $ip)[0] >= 224) return false;
        if (str_starts_with(strtolower($ip), '2002:') || str_starts_with(strtolower($ip), '2001:0:')) return false;
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE);
    }

    public function resolve(string $url): array
    {
        self::normalize($url);
        $host = trim(parse_url($url, PHP_URL_HOST), '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) $ips = [$host];
        else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            $ips = array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records ?: [])));
        }
        if (!$ips) throw new RelayException('dns_failed', 502);
        foreach ($ips as $ip) if (!self::publicIp($ip)) throw new RelayException('unsafe_address');
        usort($ips, fn ($a, $b) => (int) str_contains($a, ':') <=> (int) str_contains($b, ':'));
        return [$host, $ips[0]];
    }
}
