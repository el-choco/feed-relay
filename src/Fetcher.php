<?php

namespace ElChoco\FeedRelay;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

class Fetcher
{
    public function __construct(private readonly SafeUrl $urls) {}

    public function fetch(string $url): array
    {
        $url = SafeUrl::normalize($url);
        $started = microtime(true);
        for ($redirect = 0; $redirect <= 3; $redirect++) {
            [$host, $ip] = $this->urls->resolve($url);
            $remaining = 25 - (microtime(true) - $started);
            if ($remaining < 1) throw new RelayException('fetch_failed', 502);
            $port = parse_url($url, PHP_URL_PORT) ?: (parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80);
            $curl = curl_init($url);
            $body = '';
            $location = null;
            $tooLarge = false;
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => (int) min(15, $remaining),
                CURLOPT_PROXY => '', CURLOPT_ENCODING => '',
                CURLOPT_USERAGENT => 'el-choco-feed-relay/0.1.0-beta.3',
                CURLOPT_HTTPHEADER => ['Accept: application/rss+xml, application/atom+xml, application/vnd.api+json, application/json, application/xml, text/xml;q=0.9'],
                CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)],
                CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$location): int {
                    if (str_starts_with(strtolower($line), 'location:')) $location = trim(substr($line, 9));
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body, &$tooLarge): int {
                    if (strlen($body) + strlen($chunk) > 2097152) { $tooLarge = true; return 0; }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if (defined('CURLOPT_PROTOCOLS_STR')) curl_setopt($curl, CURLOPT_PROTOCOLS_STR, 'http,https');
            else curl_setopt($curl, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            unset($curl);
            if ($tooLarge) throw new RelayException('feed_too_large');
            if ($ok === false) throw new RelayException('fetch_failed', 502);
            if (in_array($status, [301, 302, 303, 307, 308], true) && $location && $redirect < 3) {
                $next = (string) UriResolver::resolve(new Uri($url), new Uri($location));
                if (str_starts_with($url, 'https:') && !str_starts_with($next, 'https:')) throw new RelayException('unsafe_address');
                $url = SafeUrl::normalize($next);
                continue;
            }
            if ($status !== 200) throw new RelayException($status === 429 ? 'rate_limited' : 'http_failed', 502);
            return ['body' => $body, 'url' => $url];
        }
        throw new RelayException('fetch_failed', 502);
    }
}
