<?php
declare(strict_types=1);

namespace AstrX\WebSearch;

/**
 * The bridge to SearXNG: one search, in its JSON format, cleaned like the web
 * engine's answers (text without markup, links reduced to http(s)).
 *
 * SearXNG asks many engines (Google, Bing, DuckDuckGo, Wikipedia …) and
 * merges what they return; each result names the engines that found it, and
 * the answer names the engines that didn't answer, and why (a captcha, a
 * timeout), which the tab shows when nothing came back.
 */
final class MetaSearchClient
{
    /** Results kept from one answer. */
    private const int MAX_RESULTS = 40;

    public function __construct(private readonly MetaSearchConfig $config) {}

    /**
     * @return array{ok:bool,
     *               results:list<array{title:string, url:string, href:string, snippet:string, engines:list<string>, date:string}>,
     *               unresponsive:list<array{engine:string, reason:string}>, suggestions:list<string>}
     */
    public function search(string $query, int $page): array
    {
        $fail = ['ok' => false, 'results' => [], 'unresponsive' => [], 'suggestions' => []];
        $page = max(1, min(10, $page));
        $d = $this->getJson('/search?' . http_build_query([
            'q' => $query, 'format' => 'json', 'pageno' => $page, 'safesearch' => 0,
        ], '', '&', PHP_QUERY_RFC3986));
        if ($d === null) {
            return $fail;
        }
        $results = [];
        $seen = [];
        foreach (is_array($d['results'] ?? null) ? $d['results'] : [] as $r) {
            if (!is_array($r) || count($results) >= self::MAX_RESULTS) {
                continue;
            }
            $url = self::s($r['url'] ?? null);
            if (WebSearchClient::safeHref($url) === '#' || strlen($url) > 2048 || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $engines = [];
            foreach (is_array($r['engines'] ?? null) ? $r['engines'] : [self::s($r['engine'] ?? null)] as $e) {
                $e = mb_substr(WebSearchClient::cleanText(self::s($e)), 0, 40);
                if ($e !== '' && !in_array($e, $engines, true)) {
                    $engines[] = $e;
                }
            }
            $date = self::s($r['publishedDate'] ?? null);
            $results[] = [
                'title'   => mb_substr(WebSearchClient::cleanText(self::s($r['title'] ?? null)), 0, 300),
                'url'     => WebSearchClient::cleanText($url),
                'href'    => $url,
                'snippet' => mb_substr(WebSearchClient::cleanText(self::s($r['content'] ?? null)), 0, 600),
                'engines' => array_slice($engines, 0, 8),
                'date'    => preg_match('/^\d{4}-\d\d-\d\d/', $date, $m) === 1 ? $m[0] : '',
            ];
        }
        $unresponsive = [];
        foreach (is_array($d['unresponsive_engines'] ?? null) ? $d['unresponsive_engines'] : [] as $u) {
            if (is_array($u)) {
                $name = mb_substr(WebSearchClient::cleanText(self::s($u[0] ?? null)), 0, 40);
                if ($name !== '') {
                    $unresponsive[] = ['engine' => $name, 'reason' => mb_substr(WebSearchClient::cleanText(self::s($u[1] ?? null)), 0, 80)];
                }
            }
        }
        $suggestions = [];
        foreach (is_array($d['suggestions'] ?? null) ? $d['suggestions'] : [] as $sug) {
            $sug = mb_substr(WebSearchClient::cleanText(self::s($sug)), 0, 100);
            if ($sug !== '' && count($suggestions) < 6) {
                $suggestions[] = $sug;
            }
        }
        return ['ok' => true, 'results' => $results, 'unresponsive' => array_slice($unresponsive, 0, 20), 'suggestions' => $suggestions];
    }

    /** Whether SearXNG answers its health check. */
    public function healthy(): bool
    {
        [$status, $raw] = $this->get('/healthz', 'text/plain');
        return $status === 200 && strcasecmp(trim($raw), 'OK') === 0;
    }

    /** @return array<mixed>|null */
    private function getJson(string $pathAndQuery): ?array
    {
        [$status, $raw] = $this->get($pathAndQuery, 'application/json');
        if ($status !== 200) {
            return null;
        }
        $d = json_decode($raw, true);
        return is_array($d) ? $d : null;
    }

    /** @return array{0:int, 1:string} the status (0: no answer) and the body */
    private function get(string $pathAndQuery, string $accept): array
    {
        $context = stream_context_create(['http' => [
            'method'          => 'GET',
            'timeout'         => $this->config->timeoutSeconds(),
            'ignore_errors'   => true,
            'follow_location' => 0,
            'max_redirects'   => 0,
            // SearXNG wants to know who asks (its bot detection reads these
            // even with the limiter off): the site, on loopback.
            'header'          => "Accept: {$accept}\r\nConnection: close\r\nX-Forwarded-For: 127.0.0.1\r\nX-Real-IP: 127.0.0.1\r\n",
        ]]);
        $raw = @file_get_contents($this->config->baseUrl() . $pathAndQuery, false, $context, 0, 4 * 1024 * 1024);
        $lines = http_get_last_response_headers();
        $first = is_array($lines) ? ($lines[0] ?? '') : '';
        $status = preg_match('#^HTTP/\S+\s+(\d{3})#', $first, $m) === 1 ? (int) $m[1] : 0;
        return [$status, is_string($raw) ? $raw : ''];
    }

    private static function s(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }
}
