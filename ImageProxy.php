<?php
declare(strict_types = 1);

namespace AstrX\WebSearch;

/**
 * The Images tab's pictures, fetched by the site instead of the visitor's
 * browser, so the sites they come from never see the visitor (their address,
 * their Tor exit, their browser) — what SearXNG's image proxy does.
 *
 * The page links each picture as `?img=<address>&sig=<mac>`: the mac is an
 * HMAC with a key kept in the visitor's session, so the proxy serves only
 * pictures this visitor was shown, and is no open proxy for anyone else.
 * A fetch goes only to a public address (the name is resolved once and curl
 * is pinned to that address, so a DNS answer can't turn it inward), follows
 * no redirect, stops at 4 MB and 8 seconds, and passes only PNG, JPEG, GIF,
 * WebP and AVIF (never SVG, which can carry script), sandboxed and nosniff.
 *
 * Each picture is a PHP request, and a page of image results asks for dozens
 * at once. So at most SLOTS fetches run at a time across the whole site (a
 * lock file per slot); a request that finds every slot taken gets a quick
 * 503 instead of holding a PHP worker while it waits, and a slow remote
 * server is dropped after a few seconds. The site's other pages keep their
 * workers.
 */
final class ImageProxy
{
    private const string KEY   = 'websearch.img_key';
    private const int MAX_BYTES = 4 << 20;
    private const array TYPES  = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'];
    private const int SLOTS = 4;

    /** Set by fetch(): whether it gave up because every slot was busy. */
    public static bool $busy = false;

    /** Whether pictures can go through the proxy here (a session and curl). */
    public static function available(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE && function_exists('curl_init');
    }

    /**
     * The `img` and `sig` parameters for a picture's address.
     *
     * @return array{img:string, sig:string}
     */
    public static function params(string $url): array
    {
        return ['img' => rtrim(strtr(base64_encode($url), '+/', '-_'), '='), 'sig' => self::mac($url)];
    }

    /**
     * The picture for `img` and `sig`, or null when the mac is wrong or the
     * fetch is refused or fails.
     *
     * @return array{type:string, body:string}|null
     */
    public static function fetch(string $img, string $sig): ?array
    {
        $url = base64_decode(strtr($img, '-_', '+/'), true);
        if (!is_string($url) || !self::available() || !hash_equals(self::mac($url), $sig)) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        // The session is only needed for the mac: let it go before the fetch.
        session_write_close();
        $slot = self::takeSlot();
        if ($slot === null) {
            self::$busy = true;
            return null;
        }
        try {
            return self::download($url, $host, $port);
        } finally {
            flock($slot, LOCK_UN);
            fclose($slot);
        }
    }

    /** @return array{type:string, body:string}|null */
    private static function download(string $url, string $host, int $port): ?array
    {
        $ip = self::publicAddress(trim($host, '[]'));
        if ($ip === null) {
            return null;
        }
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE         => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_CONNECTTIMEOUT  => 3,
            CURLOPT_TIMEOUT         => 6,
            // under 2 KB/s for 3 seconds: give up
            CURLOPT_LOW_SPEED_LIMIT => 2048,
            CURLOPT_LOW_SPEED_TIME  => 3,
            CURLOPT_USERAGENT       => 'Mozilla/5.0 (compatible; AstrX image proxy)',
            CURLOPT_HTTPHEADER      => ['Accept: image/avif,image/webp,image/png,image/jpeg,image/gif'],
            CURLOPT_WRITEFUNCTION   => static function ($ch, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    return 0; // abort
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = strtolower(trim(explode(';', (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE))[0]));
        curl_close($ch);
        if ($ok !== true || $status !== 200 || !in_array($type, self::TYPES, true) || $body === '') {
            return null;
        }
        return ['type' => $type, 'body' => $body];
    }

    /** @return resource|null  a held slot lock, or null when all are busy */
    private static function takeSlot(): mixed
    {
        $dir = sys_get_temp_dir();
        foreach (range(1, self::SLOTS) as $i) {
            $h = @fopen($dir . '/astrx-image-proxy.' . $i . '.lock', 'c');
            if ($h === false) {
                continue;
            }
            if (flock($h, LOCK_EX | LOCK_NB)) {
                return $h;
            }
            fclose($h);
        }
        return null;
    }

    private static function mac(string $url): string
    {
        $key = $_SESSION[self::KEY] ?? null;
        if (!is_string($key) || strlen($key) !== 64) {
            $key = bin2hex(random_bytes(32));
            $_SESSION[self::KEY] = $key;
        }
        return substr(hash_hmac('sha256', $url, $key), 0, 32);
    }

    /** The host's first address if it is public, else null. */
    private static function publicAddress(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } else {
            $ips = [];
            foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) {
                $ip = $r['ip'] ?? $r['ipv6'] ?? null;
                if (is_string($ip)) {
                    $ips[] = $ip;
                }
            }
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return null; // any inward answer: refuse the name
            }
        }
        return $ips[0] ?? null;
    }
}
