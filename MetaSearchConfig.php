<?php
declare(strict_types=1);

namespace AstrX\WebSearch;

use AstrX\Config\InjectConfig;

/**
 * Where the Search page's "Other engines" tab asks: a SearXNG instance on
 * loopback, for the site alone (on NixOS, modules/astrx-metasearch.nix).
 * Bound to the 'MetaSearchConfig' section of WebSearch.config.php.
 *
 * The base URL is normalised to an http(s) origin like WebSearchConfig's, so a
 * bad edit can't turn the bridge into a request to anything else; the visitor
 * controls only the query and the page.
 */
final class MetaSearchConfig
{
    public const string DEFAULT_BASE_URL = 'http://127.0.0.1:8888';

    /** SearXNG waits for its slowest engine; this caps the wait for it. */
    public const int MAX_TIMEOUT = 15;

    private string $baseUrl        = self::DEFAULT_BASE_URL;
    private int    $timeoutSeconds = 8;

    #[InjectConfig('base_url')]        public function setBaseUrl(string $v): void     { $this->baseUrl = self::normaliseBase($v); }
    #[InjectConfig('timeout_seconds')] public function setTimeoutSeconds(int $v): void { $this->timeoutSeconds = max(1, min(self::MAX_TIMEOUT, $v)); }

    public function baseUrl(): string     { return $this->baseUrl; }
    public function timeoutSeconds(): int { return $this->timeoutSeconds; }

    private static function normaliseBase(string $v): string
    {
        $v = rtrim(trim($v), '/');
        $scheme = parse_url($v, PHP_URL_SCHEME);
        $scheme = is_string($scheme) ? strtolower($scheme) : '';
        return $v !== '' && in_array($scheme, ['http', 'https'], true) ? $v : self::DEFAULT_BASE_URL;
    }
}
