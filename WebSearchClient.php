<?php
declare(strict_types=1);

namespace AstrX\WebSearch;

/**
 * The clear-web bridge: a zero-dependency HTTP client for the standalone
 * astrx-websearch JSON API. No curl, no Composer — a plain `file_get_contents`
 * over an http stream context with a short timeout.
 *
 * SECURITY MODEL
 * --------------
 *   * The host + scheme come only from {@see WebSearchConfig} (operator-trusted,
 *     normalised to an http(s) origin). The end user controls only `q` and
 *     `page`; `q` is rawurlencode()d and `page` is cast to int, so neither can
 *     escape the query string or reach the host/scheme. No SSRF surface.
 *   * Every network failure is swallowed (the `@` keeps the warning out of
 *     AstrX's error mask, where it would otherwise become an HTTP 500) and
 *     surfaces as a friendly `ok => false` payload — never a crash.
 *   * Results are CRAWLED, UNTRUSTED content. Every text field is decoded,
 *     strip_tags()'d and whitespace-collapsed here, so the array returned to
 *     the controller contains NO markup at all — not even the engine's own
 *     `<mark>` highlight. The template then renders each field through plain
 *     `{{ }}` (HTML-escaped) as a second, authoritative boundary. Result URLs
 *     are reduced to a safe href (http/https only, else `#`) so a hostile
 *     `javascript:` URL can never land in an anchor.
 *
 * This class has NO AstrX dependencies beyond {@see WebSearchConfig}, so it can
 * be exercised in isolation (see tests/bridge_test.php).
 */
final class WebSearchClient
{
    public function __construct(private readonly WebSearchConfig $config) {}

    /**
     * Query the backend and return a fully-sanitised, render-ready view model.
     *
     * @return array{
     *   ok: bool,
     *   total: int,
     *   page: int,
     *   page_size: int,
     *   results: list<array{title:string,url:string,href:string,host:string,snippet:string,peer:string}>
     * }
     */
    public function search(string $query, int $page, string $type = '', string $sort = '', int $perPage = 0, string $operators = ''): array
    {
        $page = max(1, $page);

        // A lens's and the visitor's own rules ride along as engine operators
        // (built and checked by Personal\LensRules, never typed by the visitor).
        $raw = $this->fetch(trim($query . ' ' . $operators), $page, $type, $sort, $perPage);
        if ($raw === null) {
            return $this->unavailable($page);
        }

        /** @var mixed $data */
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $this->unavailable($page);
        }

        return [
            'ok'        => true,
            'total'     => max(0, self::i($data['total'] ?? null)),
            'page'      => max(1, self::i($data['page'] ?? null, $page)),
            'page_size' => max(1, self::i($data['page_size'] ?? null, $this->config->perPage())),
            'results'   => $this->mapResults($data['results'] ?? null),
        ];
    }

    /**
     * What the engine knows about one host: its pages, freshness, languages,
     * best pages, and the hosts linking to it and linked from it.
     *
     * @return array{ok:bool, found:bool, host:string, pages:int, first_fetched:int, last_fetched:int,
     *               authority:float|null, quality:float|null, languages:list<array{lang:string,count:int}>,
     *               top_pages:list<array{title:string,url:string,href:string,fetched_at:int}>,
     *               inbound_links:int, linked_from:list<array{host:string,count:int}>,
     *               outbound_links:int, links_to:list<array{host:string,count:int}>, partial:bool}
     */
    public function site(string $host): array
    {
        $host = self::host($host);
        $empty = ['ok' => true, 'found' => false, 'host' => $host, 'pages' => 0, 'first_fetched' => 0, 'last_fetched' => 0,
                  'authority' => null, 'quality' => null, 'languages' => [], 'top_pages' => [], 'inbound_links' => 0, 'linked_from' => [],
                  'outbound_links' => 0, 'links_to' => [], 'partial' => false];
        if ($host === '') {
            return $empty;
        }
        [$status, $d] = $this->getJson('/api/site?host=' . rawurlencode($host));
        if ($d === null) {
            return ['ok' => $status === 404] + $empty;
        }
        $pages = [];
        foreach (is_array($d['top_pages'] ?? null) ? $d['top_pages'] : [] as $p) {
            if (!is_array($p)) {
                continue;
            }
            $url = self::cleanText(self::s($p['url'] ?? null));
            if (self::safeHref($url) === '#') {
                continue;
            }
            $pages[] = ['title' => self::cleanText(self::s($p['title'] ?? null)), 'url' => $url,
                        'href' => $url, 'fetched_at' => max(0, self::i($p['fetched_at'] ?? null))];
        }
        $authority = $d['authority'] ?? null;
        $quality = $d['quality'] ?? null;
        return [
            'ok'             => true,
            'found'          => true,
            'host'           => self::host(self::s($d['host'] ?? null)) ?: $host,
            'pages'          => max(0, self::i($d['pages'] ?? null)),
            'first_fetched'  => max(0, self::i($d['first_fetched'] ?? null)),
            'last_fetched'   => max(0, self::i($d['last_fetched'] ?? null)),
            'authority'      => is_int($authority) || is_float($authority) ? max(0.0, min(1.0, (float) $authority)) : null,
            'quality'        => is_int($quality) || is_float($quality) ? max(0.0, min(1.0, (float) $quality)) : null,
            'languages'      => self::langCounts($d['languages'] ?? null),
            'top_pages'      => $pages,
            'inbound_links'  => max(0, self::i($d['inbound_links'] ?? null)),
            'linked_from'    => self::hostCounts($d['linked_from'] ?? null),
            'outbound_links' => max(0, self::i($d['outbound_links'] ?? null)),
            'links_to'       => self::hostCounts($d['links_to'] ?? null),
            'partial'        => (bool) ($d['partial'] ?? false),
        ];
    }

    /**
     * A page's text as the crawler stored it. The text keeps its line breaks
     * but no markup.
     *
     * @return array{ok:bool, found:bool, url:string, href:string, title:string, description:string,
     *               text:string, truncated:bool, fetched_at:int, lang:string}
     */
    public function cached(string $url): array
    {
        $url = trim($url);
        $empty = ['ok' => true, 'found' => false, 'url' => '', 'href' => '#', 'title' => '', 'description' => '',
                  'text' => '', 'truncated' => false, 'fetched_at' => 0, 'lang' => ''];
        if (self::safeHref($url) === '#' || strlen($url) > 2048) {
            return $empty;
        }
        [$status, $d] = $this->getJson('/api/cached?url=' . rawurlencode($url));
        if ($d === null) {
            return ['ok' => $status === 404] + $empty;
        }
        $got = self::cleanText(self::s($d['url'] ?? null));
        $text = html_entity_decode(strip_tags(self::s($d['text'] ?? null)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', strip_tags($text));
        return [
            'ok'          => true,
            'found'       => true,
            'url'         => $got,
            'href'        => self::safeHref($got),
            'title'       => self::cleanText(self::s($d['title'] ?? null)),
            'description' => self::cleanText(self::s($d['description'] ?? null)),
            'text'        => trim($text),
            'truncated'   => (bool) ($d['truncated'] ?? false),
            'fetched_at'  => max(0, self::i($d['fetched_at'] ?? null)),
            'lang'        => self::cleanText(self::s($d['lang'] ?? null)),
        ];
    }

    /**
     * Send approved sites to the crawler's seed file (the engine's
     * POST /api/seed). ok=false when the engine is unreachable or has no
     * seed file.
     *
     * @param list<string> $urls
     * @return array{ok:bool, queued:list<string>, known:list<string>, refused:list<string>}
     */
    public function seed(array $urls): array
    {
        $fail = ['ok' => false, 'queued' => [], 'known' => [], 'refused' => []];
        $query = [];
        foreach (array_slice($urls, 0, 100) as $u) {
            $query[] = 'url=' . rawurlencode($u);
        }
        if ($query === []) {
            return ['ok' => true] + $fail;
        }
        $context = stream_context_create(['http' => [
            'method'          => 'POST',
            'timeout'         => $this->config->timeoutSeconds(),
            'ignore_errors'   => true,
            'follow_location' => 0,
            'max_redirects'   => 0,
            'header'          => "Accept: application/json\r\nConnection: close\r\nContent-Length: 0\r\n",
            'content'         => '',
        ]]);
        $raw = @file_get_contents($this->config->baseUrl() . '/api/seed?' . implode('&', $query), false, $context, 0, 1024 * 1024);
        $lines = http_get_last_response_headers();
        $first = is_array($lines) ? ($lines[0] ?? '') : '';
        if (!is_string($raw) || preg_match('#^HTTP/\S+\s+200#', $first) !== 1) {
            return $fail;
        }
        $d = json_decode($raw, true);
        if (!is_array($d)) {
            return $fail;
        }
        $list = static function (mixed $v): array {
            $out = [];
            foreach (is_array($v) ? $v : [] as $u) {
                if (is_string($u)) {
                    $out[] = self::cleanText($u);
                }
            }
            return $out;
        };
        return ['ok' => true, 'queued' => $list($d['queued'] ?? null), 'known' => $list($d['known'] ?? null),
                'refused' => $list($d['refused'] ?? null)];
    }

    /**
     * A random sample of the index's sites, small and clean ones first.
     *
     * @return array{ok:bool, sites:list<array{host:string, url:string, href:string, title:string,
     *               description:string, pages:int, quality:float|null}>}
     */
    public function explore(int $n, int $seed): array
    {
        [, $d] = $this->getJson('/api/explore?n=' . max(1, min(100, $n)) . '&seed=' . max(0, $seed));
        if ($d === null) {
            return ['ok' => false, 'sites' => []];
        }
        $sites = [];
        foreach (is_array($d['sites'] ?? null) ? $d['sites'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $url = self::cleanText(self::s($row['url'] ?? null));
            $host = self::host(self::s($row['host'] ?? null));
            if ($host === '' || self::safeHref($url) === '#') {
                continue;
            }
            $q = $row['quality'] ?? null;
            $sites[] = [
                'host'        => $host,
                'url'         => $url,
                'href'        => $url,
                'title'       => self::cleanText(self::s($row['title'] ?? null)),
                'description' => self::cleanText(self::s($row['description'] ?? null)),
                'pages'       => max(0, self::i($row['pages'] ?? null)),
                'quality'     => is_int($q) || is_float($q) ? max(0.0, min(1.0, (float) $q)) : null,
            ];
        }
        return ['ok' => true, 'sites' => $sites];
    }

    /**
     * Index exchange: this install's public key (when it publishes its index
     * to trusted installs) and what it pulled from each peer.
     *
     * @return array{ok:bool, publishing:bool, key:string, pulling:bool,
     *   peers:list<array{name:string, key:string, url:string, docs:int, last_try:int, last_ok:int, last_error:string}>}
     */
    public function exchange(): array
    {
        [, $d] = $this->getJson('/api/exchange/status');
        if ($d === null) {
            return ['ok' => false, 'publishing' => false, 'key' => '', 'pulling' => false, 'peers' => []];
        }
        $hex = static fn (mixed $v): string => is_string($v) && preg_match('/^[0-9a-f]{64}$/', $v) === 1 ? $v : '';
        $peers = [];
        foreach (is_array($d['peers'] ?? null) ? $d['peers'] : [] as $p) {
            if (!is_array($p) || $hex($p['key'] ?? null) === '') {
                continue;
            }
            $peers[] = [
                'name'       => mb_substr(self::cleanText(self::s($p['name'] ?? null)), 0, 60),
                'key'        => $hex($p['key'] ?? null),
                'url'        => mb_substr(self::cleanText(self::s($p['url'] ?? null)), 0, 300),
                'docs'       => max(0, self::i($p['docs'] ?? null)),
                'last_try'   => max(0, self::i($p['last_try'] ?? null)),
                'last_ok'    => max(0, self::i($p['last_ok'] ?? null)),
                'last_error' => mb_substr(self::cleanText(self::s($p['last_error'] ?? null)), 0, 300),
            ];
        }
        return [
            'ok'         => true,
            'publishing' => ($d['publishing'] ?? false) === true,
            'key'        => $hex($d['key'] ?? null),
            'pulling'    => ($d['pulling'] ?? false) === true,
            'peers'      => $peers,
        ];
    }

    /**
     * GET a path of the engine's API: the status and the decoded object, or
     * [status, null] when there is no JSON object (0 when unreachable).
     *
     * @return array{0:int, 1:array<mixed>|null}
     */
    private function getJson(string $pathAndQuery): array
    {
        $context = stream_context_create(['http' => [
            'method'          => 'GET',
            'timeout'         => $this->config->timeoutSeconds(),
            'ignore_errors'   => true,
            'follow_location' => 0,
            'max_redirects'   => 0,
            'header'          => "Accept: application/json\r\nConnection: close\r\n",
        ]]);
        // '@': a refused connection would otherwise be a warning, promoted to a 500.
        $raw = @file_get_contents($this->config->baseUrl() . $pathAndQuery, false, $context, 0, 4 * 1024 * 1024);
        $lines = http_get_last_response_headers();
        $first = is_array($lines) ? ($lines[0] ?? '') : '';
        $status = preg_match('#^HTTP/\S+\s+(\d{3})#', $first, $m) === 1 ? (int) $m[1] : 0;
        if (!is_string($raw) || $status !== 200) {
            return [$status, null];
        }
        $d = json_decode($raw, true);
        return [$status, is_array($d) ? $d : null];
    }

    /**
     * POST to a path of the engine's API, parameters in the query string (the
     * engine reads no body): the status and the decoded object, as getJson.
     *
     * @return array{0:int, 1:array<mixed>|null}
     */
    private function postJson(string $pathAndQuery): array
    {
        $context = stream_context_create(['http' => [
            'method'          => 'POST',
            'timeout'         => $this->config->timeoutSeconds(),
            'ignore_errors'   => true,
            'follow_location' => 0,
            'max_redirects'   => 0,
            'header'          => "Accept: application/json\r\nConnection: close\r\nContent-Length: 0\r\n",
            'content'         => '',
        ]]);
        $raw = @file_get_contents($this->config->baseUrl() . $pathAndQuery, false, $context, 0, 1024 * 1024);
        $lines = http_get_last_response_headers();
        $first = is_array($lines) ? ($lines[0] ?? '') : '';
        $status = preg_match('#^HTTP/\S+\s+(\d{3})#', $first, $m) === 1 ? (int) $m[1] : 0;
        if (!is_string($raw) || $status !== 200) {
            return [$status, null];
        }
        $d = json_decode($raw, true);
        return [$status, is_array($d) ? $d : null];
    }

    /** `page` and `limit` for a listing, within what the engine accepts. */
    private static function paging(int $page, int $limit): string
    {
        return '&page=' . max(1, min(10000, $page)) . '&limit=' . max(1, min(200, $limit));
    }

    /**
     * The sites in the index, for the admin: each with the title of its front
     * page, its pages and when the last of them was fetched. `sort`: 'pages' (the most first) or 'host'.
     *
     * @return array{ok:bool, total:int, page:int, limit:int, hosts:list<array{host:string, title:string, pages:int, last_fetched:int}>}
     */
    public function hosts(string $q, string $sort, int $page, int $limit = 50): array
    {
        [, $d] = $this->getJson('/api/hosts?q=' . rawurlencode(mb_substr(trim($q), 0, 200))
            . '&sort=' . ($sort === 'host' ? 'host' : 'pages') . self::paging($page, $limit));
        if ($d === null) {
            return ['ok' => false, 'total' => 0, 'page' => 1, 'limit' => $limit, 'hosts' => []];
        }
        $hosts = [];
        foreach (is_array($d['hosts'] ?? null) ? $d['hosts'] : [] as $row) {
            $host = is_array($row) ? self::host(self::s($row['host'] ?? null)) : '';
            if ($host === '' || !is_array($row)) {
                continue;
            }
            $hosts[] = ['host' => $host, 'title' => mb_substr(self::cleanText(self::s($row['title'] ?? null)), 0, 300),
                        'pages' => max(0, self::i($row['pages'] ?? null)),
                        'last_fetched' => max(0, self::i($row['last_fetched'] ?? null))];
        }
        return ['ok' => true, 'total' => max(0, self::i($d['total'] ?? null)), 'page' => max(1, self::i($d['page'] ?? null, 1)),
                'limit' => max(1, self::i($d['limit'] ?? null, $limit)), 'hosts' => $hosts];
    }

    /**
     * The pages in the index, of one site (`host`, exactly) or all, whose
     * address or title contains `q`, by address.
     *
     * @return array{ok:bool, total:int, page:int, limit:int, pages:list<array{url:string, href:string, title:string, fetched_at:int, status:int}>}
     */
    public function pages(string $host, string $q, int $page, int $limit = 50): array
    {
        [, $d] = $this->getJson('/api/pages?host=' . rawurlencode(self::host($host)) . '&q=' . rawurlencode(mb_substr(trim($q), 0, 200))
            . self::paging($page, $limit));
        if ($d === null) {
            return ['ok' => false, 'total' => 0, 'page' => 1, 'limit' => $limit, 'pages' => []];
        }
        $pages = [];
        foreach (is_array($d['pages'] ?? null) ? $d['pages'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $url = mb_substr(self::cleanText(self::s($row['url'] ?? null)), 0, 2000);
            if ($url === '') {
                continue;
            }
            $pages[] = ['url' => $url, 'href' => self::safeHref($url), 'title' => mb_substr(self::cleanText(self::s($row['title'] ?? null)), 0, 300),
                        'fetched_at' => max(0, self::i($row['fetched_at'] ?? null)), 'status' => self::i($row['status'] ?? null)];
        }
        return ['ok' => true, 'total' => max(0, self::i($d['total'] ?? null)), 'page' => max(1, self::i($d['page'] ?? null, 1)),
                'limit' => max(1, self::i($d['limit'] ?? null, $limit)), 'pages' => $pages];
    }

    /**
     * The crawler's seed file: the addresses each run starts from. ok=false
     * when the engine is unreachable or takes no seeds.
     *
     * @return array{ok:bool, seeds:list<string>}
     */
    public function seeds(): array
    {
        [, $d] = $this->getJson('/api/seeds');
        if ($d === null) {
            return ['ok' => false, 'seeds' => []];
        }
        $seeds = [];
        foreach (is_array($d['seeds'] ?? null) ? $d['seeds'] : [] as $u) {
            $u = is_string($u) ? mb_substr(self::cleanText($u), 0, 2000) : '';
            if ($u !== '') {
                $seeds[] = $u;
            }
        }
        return ['ok' => true, 'seeds' => $seeds];
    }

    /**
     * Take addresses out of the seed file. What was fetched stays in the index.
     *
     * @param list<string> $urls
     * @return array{ok:bool, removed:int}
     */
    public function removeSeeds(array $urls): array
    {
        $query = [];
        foreach (array_slice($urls, 0, 100) as $u) {
            $query[] = 'url=' . rawurlencode($u);
        }
        if ($query === []) {
            return ['ok' => true, 'removed' => 0];
        }
        [, $d] = $this->postJson('/api/seeds/remove?' . implode('&', $query));
        return $d === null ? ['ok' => false, 'removed' => 0] : ['ok' => true, 'removed' => max(0, self::i($d['removed'] ?? null))];
    }

    /**
     * Take a site (`kind` 'host': it and its subdomains, also out of the seed
     * file) or one page ('url') out of the index, from every answer at once
     * and never crawled again; with `$exclude` false, give it back.
     *
     * @return array{ok:bool, changed:bool, seeds_removed:int}
     */
    public function exclude(string $kind, string $value, bool $exclude): array
    {
        $param = $kind === 'host' ? 'host' : 'url';
        [, $d] = $this->postJson(($exclude ? '/api/exclude?' : '/api/allow?') . $param . '=' . rawurlencode(mb_substr(trim($value), 0, 2000)));
        if ($d === null) {
            return ['ok' => false, 'changed' => false, 'seeds_removed' => 0];
        }
        return ['ok' => true, 'changed' => ($d['changed'] ?? false) === true, 'seeds_removed' => max(0, self::i($d['seeds_removed'] ?? null))];
    }

    /**
     * What the admin took out of the index.
     *
     * @return array{ok:bool, hosts:list<string>, urls:list<string>}
     */
    public function excluded(): array
    {
        [, $d] = $this->getJson('/api/excluded');
        if ($d === null) {
            return ['ok' => false, 'hosts' => [], 'urls' => []];
        }
        $hosts = [];
        foreach (is_array($d['hosts'] ?? null) ? $d['hosts'] : [] as $h) {
            $h = self::host(self::s($h));
            if ($h !== '') {
                $hosts[] = $h;
            }
        }
        $urls = [];
        foreach (is_array($d['urls'] ?? null) ? $d['urls'] : [] as $u) {
            $u = mb_substr(self::cleanText(self::s($u)), 0, 2000);
            if ($u !== '') {
                $urls[] = $u;
            }
        }
        return ['ok' => true, 'hosts' => $hosts, 'urls' => $urls];
    }

    /**
     * Ask the engine for a crawl run (POST /api/crawl-now). The engine leaves a
     * request beside its index; the service manager starts the crawl (on
     * NixOS, a path unit). `requested` is when it was first asked; `already`:
     * it had been asked already and not yet started.
     *
     * @return array{ok:bool, requested:int, already:bool}
     */
    public function crawlNow(): array
    {
        $context = stream_context_create(['http' => [
            'method'          => 'POST',
            'timeout'         => $this->config->timeoutSeconds(),
            'ignore_errors'   => true,
            'follow_location' => 0,
            'max_redirects'   => 0,
            'header'          => "Accept: application/json\r\nConnection: close\r\nContent-Length: 0\r\n",
            'content'         => '',
        ]]);
        $raw = @file_get_contents($this->config->baseUrl() . '/api/crawl-now', false, $context, 0, 64 * 1024);
        $lines = http_get_last_response_headers();
        $first = is_array($lines) ? ($lines[0] ?? '') : '';
        $d = is_string($raw) && preg_match('#^HTTP/\S+\s+200#', $first) === 1 ? json_decode($raw, true) : null;
        if (!is_array($d)) {
            return ['ok' => false, 'requested' => 0, 'already' => false];
        }
        return ['ok' => true, 'requested' => max(0, self::i($d['requested'] ?? null)), 'already' => ($d['already'] ?? false) === true];
    }

    /** @return list<array{host:string, count:int}> */
    private static function hostCounts(mixed $rows): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $host = is_array($r) ? self::host(self::s($r['host'] ?? null)) : '';
            if ($host !== '' && is_array($r)) {
                $out[] = ['host' => $host, 'count' => max(0, self::i($r['count'] ?? null))];
            }
        }
        return $out;
    }

    /** @return list<array{lang:string, count:int}> */
    private static function langCounts(mixed $rows): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $lang = is_array($r) ? self::cleanText(self::s($r['lang'] ?? null)) : '';
            if ($lang !== '' && is_array($r)) {
                $out[] = ['lang' => $lang, 'count' => max(0, self::i($r['count'] ?? null))];
            }
        }
        return $out;
    }

    /** A host name as the engine stores it, or '' for anything else. */
    public static function host(string $h): string
    {
        $h = strtolower(trim($h));
        return preg_match('/^[a-z0-9]([a-z0-9-]{0,62}\.)*[a-z0-9-]{1,63}$|^\[[0-9a-f:.]+\]$/', $h) === 1 && strlen($h) <= 253 ? $h : '';
    }

    /**
     * Perform the GET. Returns the raw body, or null on any transport error /
     * timeout. `@` suppression is deliberate: a connection-refused warning is
     * in AstrX's error mask and would be promoted to a 500 otherwise.
     */
    private function fetch(string $query, int $page, string $type = '', string $sort = '', int $perPage = 0): ?string
    {
        $url = $this->config->baseUrl()
            . '/api/search?q=' . rawurlencode($query)
            . '&page=' . $page;
        // Whitelisted, code-controlled extras. The controller only ever passes
        // known-safe tokens; rawurlencode is belt-and-braces so nothing here can
        // alter the host/scheme (no SSRF surface).
        if ($type !== '') {
            $url .= '&type=' . rawurlencode($type);
        }
        if ($sort !== '') {
            $url .= '&sort=' . rawurlencode($sort);
        }
        if ($perPage > 0) {
            $url .= '&page_size=' . $perPage;
        }

        $context = stream_context_create(['http' => [
            'method'          => 'GET',
            'timeout'         => $this->config->timeoutSeconds(),
            'ignore_errors'   => true,   // read the body even on a 4xx/5xx status
            'follow_location' => 0,      // never chase a redirect (SSRF hardening)
            'max_redirects'   => 0,
            'header'          => "Accept: application/json\r\nConnection: close\r\n",
        ]]);

        $raw = @file_get_contents($url, false, $context);
        return is_string($raw) ? $raw : null;
    }

    /**
     * Project the untrusted JSON `results` array onto the sanitised view model.
     *
     * @return list<array{title:string,url:string,href:string,host:string,snippet:string,peer:string}>
     */
    private function mapResults(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $url = self::cleanText(self::s($row['url'] ?? null));
            $out[] = [
                'title'   => self::cleanText(self::s($row['title'] ?? null)),
                'url'     => $url,
                'href'    => self::safeHref($url),
                'host'    => self::cleanText(self::s($row['host'] ?? null)),
                // Clear-web API field is `snippet_html` and carries <mark> markup.
                'snippet' => self::cleanText(self::s($row['snippet_html'] ?? null)),
                // The install this result came from, when a trusted peer
                // crawled it rather than this one.
                'peer'    => mb_substr(self::cleanText(self::s($row['peer'] ?? null)), 0, 60),
            ];
        }
        return $out;
    }

    /**
     * Images the crawler saw on its pages whose alt text, title or nearby text
     * hold the query (the engine's /api/images): the picture's address, its
     * caption, and the page it is on. Only http(s) pictures and pages; the same
     * picture on several pages is one result.
     *
     * @return array{ok:bool, page:int, has_more:bool,
     *               results:list<array{src:string, caption:string, page_url:string, page_href:string, host:string}>}
     */
    public function images(string $query, int $page, int $limit = 30): array
    {
        $page  = max(1, min(100, $page));
        $limit = max(1, min(100, $limit));
        [, $d] = $this->getJson('/api/images?q=' . rawurlencode($query) . '&page=' . $page . '&limit=' . $limit);
        if ($d === null) {
            return ['ok' => false, 'page' => $page, 'has_more' => false, 'results' => []];
        }
        $out = [];
        foreach (is_array($d['results'] ?? null) ? $d['results'] : [] as $r) {
            if (!is_array($r)) {
                continue;
            }
            $src     = self::s($r['src'] ?? null);
            $pageUrl = self::s($r['page_url'] ?? null);
            if (self::safeHref($src) === '#' || strlen($src) > 2048 || self::safeHref($pageUrl) === '#') {
                continue;
            }
            $alt   = self::cleanText(self::s($r['alt'] ?? null));
            $title = self::cleanText(self::s($r['title'] ?? null));
            $out[] = [
                'src'       => $src,
                'caption'   => mb_substr($alt !== '' ? $alt : ($title !== '' ? $title : basename((string) parse_url($src, PHP_URL_PATH))), 0, 160),
                'page_url'  => self::cleanText($pageUrl),
                'page_href' => $pageUrl,
                'host'      => self::host(self::s($r['host'] ?? null)),
            ];
        }
        return ['ok' => true, 'page' => $page, 'has_more' => (bool) ($d['has_more'] ?? false), 'results' => $out];
    }

    /**
     * What the crawler did on its last run (the engine's /api/crawl), for the
     * admin pages: when it ran, what it fetched, and the sites that failed,
     * with why. `last` is null when no run has reported yet (the crawler
     * never ran, or ran before it reported); `seeds` is null when the engine
     * takes no seeds. `old`: the engine answers but has no /api/crawl, so it
     * is from before the report (and before it could fetch HTTPS).
     *
     * `requested`: when a run was asked for and not yet started (null: none).
     * `https_via`: the curl the last run fetched HTTPS through ('' none, so
     * HTTPS pages failed; null: the run is from before the report said).
     *
     * @return array{ok:bool, old:bool, seeds:int|null, requested:int|null, last:array{started:int, finished:int, running:bool, error:string,
     *               seeded:int, fetched:int, indexed:int, errors:int, robots_blocked:int, unchanged:int, docs:int, https_via:string|null,
     *               problems:list<array{host:string, errors:int, robots:int, example_url:string, example:string}>}|null}
     */
    public function crawl(): array
    {
        [$status, $d] = $this->getJson('/api/crawl');
        if ($d === null) {
            return ['ok' => false, 'old' => $status === 404, 'seeds' => null, 'requested' => null, 'last' => null];
        }
        $seeds = $d['seeds'] ?? null;
        $l = $d['last'] ?? null;
        $last = null;
        if (is_array($l)) {
            $problems = [];
            foreach (is_array($l['problems'] ?? null) ? $l['problems'] : [] as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $host = self::cleanText(self::s($p['host'] ?? null));
                if ($host === '') {
                    continue;
                }
                $problems[] = [
                    'host'        => mb_substr($host, 0, 255),
                    'errors'      => max(0, self::i($p['errors'] ?? null)),
                    'robots'      => max(0, self::i($p['robots'] ?? null)),
                    'example_url' => mb_substr(self::cleanText(self::s($p['example_url'] ?? null)), 0, 300),
                    'example'     => mb_substr(self::cleanText(self::s($p['example'] ?? null)), 0, 300),
                ];
            }
            $finished = $l['finished'] ?? null;
            $last = [
                'started'        => max(0, self::i($l['started'] ?? null)),
                'finished'       => max(0, self::i($finished)),
                'running'        => $finished === null,
                'error'          => mb_substr(self::cleanText(self::s($l['error'] ?? null)), 0, 500),
                'seeded'         => max(0, self::i($l['seeded'] ?? null)),
                'fetched'        => max(0, self::i($l['fetched'] ?? null)),
                'indexed'        => max(0, self::i($l['indexed'] ?? null)),
                'errors'         => max(0, self::i($l['errors'] ?? null)),
                'robots_blocked' => max(0, self::i($l['robots_blocked'] ?? null)),
                'unchanged'      => max(0, self::i($l['unchanged'] ?? null)),
                'docs'           => max(0, self::i($l['docs'] ?? null)),
                'https_via'      => is_string($l['https_via'] ?? null) ? mb_substr(self::cleanText($l['https_via']), 0, 255) : null,
                'problems'       => $problems,
            ];
        }
        $requested = $d['requested'] ?? null;
        return ['ok' => true, 'old' => false, 'seeds' => is_int($seeds) ? max(0, $seeds) : null,
                'requested' => is_int($requested) && $requested > 0 ? $requested : null, 'last' => $last];
    }

    /**
     * How many documents the engine has indexed (its /metrics), or null when
     * it can't be asked. A search that finds nothing in an empty index is
     * told apart this way from one that just had no match.
     */
    public function docCount(): ?int
    {
        $context = stream_context_create(['http' => [
            'method'          => 'GET',
            'timeout'         => $this->config->timeoutSeconds(),
            'ignore_errors'   => true,
            'follow_location' => 0,
            'max_redirects'   => 0,
            'header'          => "Accept: text/plain\r\nConnection: close\r\n",
        ]]);
        $raw = @file_get_contents($this->config->baseUrl() . '/metrics', false, $context, 0, 256 * 1024);
        $lines = http_get_last_response_headers();
        $first = is_array($lines) ? ($lines[0] ?? '') : '';
        if (!is_string($raw) || preg_match('#^HTTP/\S+\s+200#', $first) !== 1) {
            return null;
        }
        return self::metric($raw, 'websearch_docs');
    }

    /** The value of one gauge in Prometheus text, or null when it isn't there. */
    public static function metric(string $text, string $name): ?int
    {
        if (preg_match('/^' . preg_quote($name, '/') . '\s+(\d+)(?:\.\d+)?\s*$/m', $text, $m) !== 1) {
            return null;
        }
        return (int) $m[1];
    }

    /**
     * @return array{ok:bool,total:int,page:int,page_size:int,results:list<array{title:string,url:string,href:string,host:string,snippet:string,peer:string}>}
     */
    private function unavailable(int $page): array
    {
        return [
            'ok'        => false,
            'total'     => 0,
            'page'      => $page,
            'page_size' => $this->config->perPage(),
            'results'   => [],
        ];
    }

    /**
     * Reduce an untrusted string to tag-free plain text: decode entities first
     * (so an entity-hidden `<script>` is surfaced), strip ALL tags, then
     * collapse whitespace. The result contains no `<`/`>` markup, so even before
     * the template's `{{ }}` escaping nothing raw from the engine survives.
     */
    public static function cleanText(string $s): string
    {
        if ($s === '') {
            return '';
        }
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = strip_tags($s);
        $collapsed = preg_replace('/\s+/u', ' ', $s);
        return trim(is_string($collapsed) ? $collapsed : $s);
    }

    /**
     * A link target safe to drop into an href: the URL only if it is http(s),
     * otherwise `#`. Blocks javascript:/data: and other scheme-based XSS.
     */
    public static function safeHref(string $url): string
    {
        if ($url === '') {
            return '#';
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $scheme = is_string($scheme) ? strtolower($scheme) : '';
        return in_array($scheme, ['http', 'https'], true) ? $url : '#';
    }

    /** Cast mixed→string safely (PHPStan level 10). */
    private static function s(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /** Cast mixed→int safely (PHPStan level 10). */
    private static function i(mixed $v, int $default = 0): int
    {
        return is_int($v) ? $v : (is_numeric($v) ? (int) $v : $default);
    }
}
