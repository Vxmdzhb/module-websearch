<?php
declare(strict_types=1);

namespace AstrX\WebSearch\Controller;

use AstrX\Template\ContextScope;
use AstrX\Auth\Gate;
use AstrX\Http\Request;
use AstrX\I18n\Translator;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\Routing\UrlGenerator;
use AstrX\Template\TemplateVars;
use AstrX\WebSearch\Personal\Personalizer;
use AstrX\WebSearch\WebSearchClient;
use AstrX\WebSearch\ImageProxy;
use AstrX\Http\Response;
use AstrX\Kernel\AbstractController;
use AstrX\Page\PagePermission;
use AstrX\Admin\AdminPermission;
use AstrX\Search\SearchSections;

/**
 * Clear-web search — a no-JavaScript GET form that bridges to the standalone,
 * localhost-only astrx-websearch engine over its JSON API. This is a SEPARATE
 * page from the internal site search (SiteSearchController) and the onion search
 * (OnionSearchController); the three are intentionally NOT merged.
 *
 * The page is seeded with file_name 'web_search' so the reflection router
 * resolves it to THIS class (str_replace('_','',ucwords('web_search','_')) .
 * 'Controller'); its URL slug is WORDING_WEBSEARCH ('websearch'). All HTTP,
 * JSON parsing and sanitisation happen in WebSearchClient; this controller only
 * translates, shapes the view model and gates access. Public: gated by
 * page.view (granted to guests), exactly like the internal search.
 *
 * Two more views hang off the results: `?site=<host>`, what the index knows
 * about a site, and `?cached=<url>`, the text of a page as it was crawled, so
 * a visitor can read it without visiting the site.
 *
 * Every result field arrives from WebSearchClient already stripped of markup and
 * is rendered through plain `{{ }}` (escaped) in web_search.html — never `{{&}}`
 * — so crawled, untrusted content has zero XSS surface on the AstrX side.
 */
final class WebSearchController extends AbstractController
{
    public function __construct(
        DiagnosticsCollector                    $collector,
        private readonly TemplateVars $ctx,
        private readonly Request                $request,
        private readonly Gate                   $gate,
        private readonly Translator             $t,
        private readonly UrlGenerator           $urlGen,
        private readonly WebSearchClient        $client,
        private readonly Personalizer           $personal,
        private readonly SearchSections $sections,
    ) {
        parent::__construct($collector);
    }

    /** Vertical tabs offered on the page; the first is the default. */
    /** Time range → days back. */
    private const array TIMES = ['d' => 1, 'w' => 7, 'm' => 31, 'y' => 366];
    private const array VERTICALS = ['web', 'news', 'images', 'files'];

    /** Pictures on a page of the Images vertical. */
    private const int IMAGES_PER_PAGE = 30;

    /** Order-by choices (mapped to the engine's relevance|fresh sort). */
    private const array ORDERS = ['relevance', 'newest'];

    /** Results-per-page: a free integer input, clamped to this range. */
    private const int PER_PAGE_DEFAULT = 10;
    private const int PER_PAGE_MIN = 1;
    private const int PER_PAGE_MAX = 100;

    /** @return Result<mixed> */
    public function handle(): Result
    {
        // Admin → Search can switch this section off.
        if (!$this->sections->isOn('web')) {
            return $this->notFound();
        }
        $this->t->load('WebSearch');

        if ($this->gate->cannot(PagePermission::VIEW)) {
            return $this->notFound();
        }

        // A picture of the Images tab, fetched by the site (ImageProxy).
        $img = self::queryStr($this->request, 'img');
        if ($img !== '') {
            $this->sendImage($img, self::queryStr($this->request, 'sig'));
        }

        $q    = self::queryStr($this->request, 'q');
        $page = max(1, self::queryInt($this->request, 'pn', self::queryInt($this->request, 'page', 1)));

        // Whitelisted controls — anything else falls back to the default.
        $type = self::queryStr($this->request, 'type');
        if (!in_array($type, self::VERTICALS, true)) {
            $type = 'web';
        }
        $order = self::queryStr($this->request, 'order');
        if (!in_array($order, self::ORDERS, true)) {
            $order = 'relevance';
        }
        // Time range: pages fetched in the last day, week, month or year,
        // asked of the engine with its own after: operator.
        $time = self::queryStr($this->request, 'time');
        if (!isset(self::TIMES[$time])) {
            $time = '';
        }
        $engineQ = $time === '' ? $q : $q . ' after:' . gmdate('Y-m-d', time() - self::TIMES[$time] * 86400);
        // Results per page: a free number input, clamped to a sane range.
        $perPage = self::queryInt($this->request, 'per_page', self::PER_PAGE_DEFAULT);
        $perPage = max(self::PER_PAGE_MIN, min(self::PER_PAGE_MAX, $perPage));
        // Map UI tokens → engine params (type=web is the engine default; order
        // "newest" → sort=fresh).
        $engineType = $type === 'web' ? '' : $type;
        $engineSort = $order === 'newest' ? 'fresh' : 'relevance';

        $slug       = $this->t->t('WORDING_WEBSEARCH');
        $formAction = $this->urlGen->toPage($slug);

        // The lens the visitor picked (the site's or their own), if any.
        $lens = $this->personal->lens(self::queryInt($this->request, 'lens', 0));
        $lensId = $lens['id'] ?? 0;
        $loggedIn = $this->personal->userId() !== '';
        $lensOptions = [['value' => 0, 'label' => $this->t->t('websearch.lens.none'), 'selected' => $lensId === 0]];
        foreach ($this->personal->lenses() as $l) {
            $lensOptions[] = ['value' => $l['id'], 'label' => $l['name'], 'selected' => $l['id'] === $lensId];
        }
        $this->ctx->set('lens_options', $lensOptions);
        $this->ctx->set('has_lenses', count($lensOptions) > 1);
        $this->ctx->set('lens_active', $lens !== null ? [[
            'name'        => $lens['name'],
            'picked'      => $this->t->t('websearch.lens.picked', ['name' => $lens['name']]),
            'description' => $lens['description'],
        ]] : []);
        $this->ctx->set('logged_in', $loggedIn);
        $this->ctx->set('explore_url', $this->urlGen->toPage($this->t->t('WORDING_WEB_EXPLORE')));
        $this->ctx->set('prefs_url', $this->urlGen->toPage($this->t->t('WORDING_WEB_PREFS')));
        $this->ctx->set('submit_url', $this->urlGen->toPage($this->t->t('WORDING_WEB_SUBMIT')));

        $this->ctx->set('view_site', false);
        $this->ctx->set('view_cached', false);
        $siteParam   = self::queryStr($this->request, 'site');
        $cachedParam = self::queryStr($this->request, 'cached');
        if ($siteParam !== '') {
            $this->siteView($slug, $siteParam);
        } elseif ($cachedParam !== '') {
            $this->cachedView($slug, $cachedParam);
        }
        // Carried on every tab / pager / form link so the vertical, order and
        // page size survive navigation.
        $state = ['type' => $type, 'order' => $order, 'per_page' => $perPage] + ($lensId > 0 ? ['lens' => $lensId] : []) + ($time !== '' ? ['time' => $time] : []);

        $searched    = $q !== '';
        $unavailable = false;
        $results     = [];
        $images      = [];
        $total       = 0;
        $hasPrev     = false;
        $hasNext     = false;
        $prevUrl     = '';
        $nextUrl     = '';

        if ($searched && $type === 'images') {
            // Pictures the crawler saw, matched on their alt text, title and the
            // words around them. The site fetches them (ImageProxy), so their
            // sites never see the visitor; without the proxy none are shown.
            $resp = $this->client->images($engineQ, $page, self::IMAGES_PER_PAGE);
            if ($resp['ok'] && ImageProxy::available()) {
                foreach ($resp['results'] as $im) {
                    $images[] = ['src' => $this->urlGen->toPage($slug, ImageProxy::params($im['src'])), 'link' => $im['src']] + $im
                        + ['site_url' => $im['host'] !== '' ? $this->urlGen->toPage($slug, ['site' => $im['host']]) : ''];
                }
                $total = ($page - 1) * self::IMAGES_PER_PAGE + count($images);
                if ($page > 1) {
                    $hasPrev = true;
                    $prevUrl = $this->urlGen->toPage($slug, ['q' => $q, 'pn' => $page - 1] + $state);
                }
                if ($resp['has_more']) {
                    $hasNext = true;
                    $nextUrl = $this->urlGen->toPage($slug, ['q' => $q, 'pn' => $page + 1] + $state);
                }
            } else {
                $unavailable = true;
            }
        } elseif ($searched) {
            $resp = $this->client->search($engineQ, $page, $engineType, $engineSort, $perPage, $this->personal->operators($lens));
            if ($resp['ok']) {
                $total    = $resp['total'];
                $page     = $resp['page'];
                $pageSize = $resp['page_size'];
                foreach ($resp['results'] as $r) {
                    $results[] = [
                        // Fall back to the URL as the link text when the crawl
                        // captured no <title>. Both are already sanitised.
                        'title'   => $r['title'] !== '' ? $r['title'] : $r['url'],
                        'url'     => $r['url'],
                        'href'    => $r['href'],
                        'host'    => $r['host'],
                        'snippet' => $r['snippet'],
                        'peer'    => $r['peer'] !== '' ? $this->t->t('websearch.from_peer', ['peer' => $r['peer']]) : '',
                        'links'   => self::resultLinks($this->urlGen, $this->t, $slug, $r['url'], $r['host'], $loggedIn,
                            $r['title'], $this->urlGen->toPage($slug, ['q' => $q] + $state + ($page > 1 ? ['pn' => $page] : []))),
                    ];
                }
                $last = max(1, intdiv($total + $pageSize - 1, $pageSize));
                if ($page > 1) {
                    $hasPrev = true;
                    $prevUrl = $this->urlGen->toPage($slug, ['q' => $q, 'pn' => $page - 1] + $state);
                }
                if ($page < $last) {
                    $hasNext = true;
                    $nextUrl = $this->urlGen->toPage($slug, ['q' => $q, 'pn' => $page + 1] + $state);
                }
            } else {
                $unavailable = true;
            }
        }
        // Nothing found: an empty index (no crawler has run yet) is said so,
        // instead of an ordinary "no results" that hides it. Staff get why.
        $indexEmpty = $searched && !$unavailable && $results === [] && $images === [] && $this->client->docCount() === 0;
        $isStaff    = $this->gate->can(AdminPermission::ACCESS);
        $this->ctx->set('index_empty', $indexEmpty);
        $this->ctx->set('lbl_index_empty', $this->t->t('websearch.index_empty'));
        $this->ctx->set('staff_hint', !$isStaff ? '' : $this->t->t(
            $unavailable ? 'websearch.hint_unavailable' : 'websearch.hint_index_empty'));

        // Data values are SHARED: safe to render in the HTML AND to expose to an
        // API caller should the operator later flip page.api_enabled on. The
        // key is 'web_results', NOT 'results' — DefaultTemplateContext reserves
        // 'results' for the diagnostic message list and clobbers it in finalise().
        $this->ctx->set('form_action', $formAction);
        $this->ctx->setShared('query',               $q);
        $this->ctx->setShared('searched',            $searched);
        $this->ctx->setShared('backend_unavailable', $unavailable);
        $this->ctx->setShared('web_results',         $results);
        $this->ctx->setShared('image_results',       $images);
        $this->ctx->setShared('has_results',         $results !== [] || $images !== []);
        $this->ctx->setShared('result_count',        $type === 'images'
            ? $this->t->t('websearch.images.count', ['from' => ($page - 1) * self::IMAGES_PER_PAGE + 1, 'to' => $total])
            : $this->t->t('websearch.result_count', ['count' => $total]));
        $this->ctx->set('is_images', $type === 'images');
        $this->ctx->setShared('page_num',            $page);

        // Controls: current values (hidden fields keep them on query submit),
        // the vertical tabs, and the per-page + order <select> option lists.
        $this->ctx->set('cur_type',         $type);
        $this->ctx->set('cur_order',        $order);
        $this->ctx->set('cur_per_page',     $perPage);
        $this->ctx->set('verticals',        $this->buildVerticals($slug, $q, $type, $order, $perPage, $lensId));
        $this->ctx->set('order_options',    $this->buildOrderOptions($order));
        $timeOptions = [['value' => '', 'label' => $this->t->t('websearch.time.any'), 'selected' => $time === '']];
        foreach (array_keys(self::TIMES) as $k) {
            $timeOptions[] = ['value' => $k, 'label' => $this->t->t('websearch.time.' . $k), 'selected' => $k === $time];
        }
        $this->ctx->set('time_options', $timeOptions);

        $this->ctx->set('has_prev', $hasPrev);
        $this->ctx->set('prev_url', $prevUrl);
        $this->ctx->set('has_next', $hasNext);
        $this->ctx->set('next_url', $nextUrl);

        $this->setLabels();
        if ($type === 'images') {
            $this->ctx->set('lbl_no_results', $this->t->t('websearch.images.none'));
        }

        return $this->ok();
    }

    /**
     * The "Cached" and "Site" links under a result, and for members
     * "Personalize" and "Report" (to the moderators; $title names the result
     * in the report, $back is where the report form returns). Static, so the
     * Search page's Web tab builds the same ones.
     *
     * @return list<array{label:string,url:string}>
     */
    public static function resultLinks(
        UrlGenerator $urlGen, Translator $t, string $slug, string $url, string $host,
        bool $member = false, string $title = '', string $back = '',
    ): array {
        $links = [];
        if ($url !== '' && $url !== '#') {
            $links[] = ['label' => $t->t('websearch.link.cached'), 'url' => $urlGen->toPage($slug, ['cached' => $url])];
        }
        $host = WebSearchClient::host($host);
        if ($host !== '') {
            $links[] = ['label' => $t->t('websearch.link.site'), 'url' => $urlGen->toPage($slug, ['site' => $host])];
            if ($member) {
                // Boost, lower, block or pin this site, on the preferences page.
                $links[] = ['label' => $t->t('websearch.link.prefs'),
                            'url' => $urlGen->toPage($t->t('WORDING_WEB_PREFS'), ['host' => $host])];
            }
        }
        if ($member && preg_match('~^https?://~i', $url) === 1) {
            $links[] = ['label' => $t->t('websearch.link.report'),
                        'url' => $urlGen->toPage($t->t('WORDING_REPORT'), array_filter([
                            'type' => 'result', 'id' => $url, 'title' => mb_substr($title, 0, 200), 'back' => $back,
                        ], static fn (string $v): bool => $v !== ''))];
        }
        return $links;
    }

    /** Send the proxied picture, or a 404, and stop. */
    private function sendImage(string $img, string $sig): never
    {
        $pic = ImageProxy::fetch($img, $sig);
        $response = Response::text($pic['body'] ?? '', $pic !== null ? 200 : (ImageProxy::$busy ? 503 : 404));
        $h = $response->headers();
        if ($pic === null && ImageProxy::$busy) {
            $h->set('Retry-After', '2');
        }
        $h->set('Content-Type', $pic['type'] ?? 'text/plain; charset=utf-8');
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $h->set('Referrer-Policy', 'no-referrer');
        $h->set('Cache-Control', $pic === null ? 'no-store' : 'private, max-age=604800, immutable');
        $response->send()->drainTo($this->collector);
        exit;
    }

    private function siteView(string $slug, string $host): void
    {
        $r = $this->client->site($host);
        $this->ctx->set('view_site', true);
        $this->ctx->set('site_unavailable', !$r['ok']);
        $this->ctx->set('site_found', $r['ok'] && $r['found']);
        $this->ctx->set('site_missing', $r['ok'] && !$r['found']);
        $this->ctx->set('site_host', $r['host'] !== '' ? $r['host'] : $host);
        $this->ctx->set('site_pages', $r['pages']);
        $this->ctx->set('site_first', self::date($r['first_fetched']));
        $this->ctx->set('site_last', self::date($r['last_fetched']));
        $this->ctx->set('site_authority', $r['authority'] !== null ? number_format($r['authority'] * 100, 1) . ' / 100' : '—');
        $this->ctx->set('site_quality', $r['quality'] !== null ? number_format($r['quality'] * 100, 0) . ' / 100' : '—');
        $this->ctx->set('site_prefs_url', $this->personal->userId() !== ''
            ? $this->urlGen->toPage($this->t->t('WORDING_WEB_PREFS'), ['host' => $r['host']]) : '');
        $this->ctx->set('site_languages', implode(', ', array_map(
            static fn(array $l): string => $l['lang'] . ' (' . $l['count'] . ')', $r['languages'])) ?: '—');
        $this->ctx->set('site_search_url', $this->urlGen->toPage($slug, ['q' => 'site:' . $r['host']]));
        $pages = [];
        foreach ($r['top_pages'] as $p) {
            $pages[] = [
                'title'      => $p['title'] !== '' ? $p['title'] : $p['url'],
                'url'        => $p['url'],
                'href'       => $p['href'],
                'date'       => self::date($p['fetched_at']),
                'cached_url' => $this->urlGen->toPage($slug, ['cached' => $p['url']]),
            ];
        }
        $this->ctx->set('site_top_pages', $pages);
        $this->ctx->set('site_inbound', $r['inbound_links']);
        $this->ctx->set('site_linked_from', $this->hostRows($slug, $r['linked_from']));
        $this->ctx->set('site_outbound', $r['outbound_links']);
        $this->ctx->set('site_links_to', $this->hostRows($slug, $r['links_to']));
        $this->ctx->set('site_partial', $r['partial']);
    }

    /**
     * @param list<array{host:string, count:int}> $rows
     * @return list<array{host:string, count:int, url:string}>
     */
    private function hostRows(string $slug, array $rows): array
    {
        $out = [];
        foreach ($rows as $h) {
            $out[] = ['host' => $h['host'], 'count' => $h['count'], 'url' => $this->urlGen->toPage($slug, ['site' => $h['host']])];
        }
        return $out;
    }

    private function cachedView(string $slug, string $url): void
    {
        $c = $this->client->cached($url);
        $this->ctx->set('view_cached', true);
        $this->ctx->set('cached_unavailable', !$c['ok']);
        $this->ctx->set('cached_found', $c['ok'] && $c['found']);
        $this->ctx->set('cached_missing', $c['ok'] && !$c['found']);
        $this->ctx->set('cached_url', $c['url'] !== '' ? $c['url'] : $url);
        $this->ctx->set('cached_href', $c['href']);
        $this->ctx->set('cached_title', $c['title'] !== '' ? $c['title'] : $c['url']);
        $this->ctx->set('cached_note', $this->t->t('websearch.cached.note', ['date' => self::date($c['fetched_at'])]));
        $this->ctx->set('cached_paragraphs', array_map(static fn(string $p): array => ['text' => $p], self::paragraphs($c['text'])));
        $this->ctx->set('cached_truncated', $c['truncated']);
        $host = (string) parse_url($c['url'], PHP_URL_HOST);
        $this->ctx->set('cached_site_url', WebSearchClient::host($host) !== ''
            ? $this->urlGen->toPage($slug, ['site' => WebSearchClient::host($host)]) : '');
    }

    /**
     * The stored text, which the crawler keeps on one line, cut into
     * paragraphs of about 600 characters at sentence ends, so it can be read.
     *
     * @return list<string>
     */
    private static function paragraphs(string $text): array
    {
        $out = [];
        foreach (preg_split('/\n\s*\n/u', $text) ?: [] as $block) {
            $block = trim((string) preg_replace('/\s+/u', ' ', $block));
            while (mb_strlen($block) > 900) {
                $cut = mb_strpos($block, '. ', 600);
                if ($cut === false || $cut > 1500) {
                    $cut = mb_strpos($block, ' ', 800);
                }
                if ($cut === false) {
                    break;
                }
                $out[] = mb_substr($block, 0, $cut + 1);
                $block = trim(mb_substr($block, $cut + 1));
            }
            if ($block !== '') {
                $out[] = $block;
            }
        }
        return $out;
    }

    private static function date(int $ts): string
    {
        return $ts > 0 ? gmdate('Y-m-d H:i', $ts) . ' UTC' : '—';
    }

    /**
     * Vertical tabs (Web / News / Images / Files). Each link preserves the query, order
     * and page size; the engine treats an absent/"web" type as the default.
     *
     * @return list<array{key:string,label:string,url:string,active:bool}>
     */
    private function buildVerticals(string $slug, string $q, string $type, string $order, int $perPage, int $lensId = 0): array
    {
        $out = [];
        foreach (self::VERTICALS as $v) {
            $params = ['type' => $v, 'order' => $order, 'per_page' => $perPage] + ($lensId > 0 ? ['lens' => $lensId] : []);
            if ($q !== '') {
                $params['q'] = $q;
            }
            $out[] = [
                'key'    => $v,
                'label'  => $this->t->t('websearch.vertical.' . $v),
                'url'    => $this->urlGen->toPage($slug, $params),
                'active' => $v === $type,
            ];
        }
        return $out;
    }

    /** @return list<array{value:string,label:string,selected:bool}> */
    private function buildOrderOptions(string $cur): array
    {
        $out = [];
        foreach (self::ORDERS as $o) {
            $out[] = [
                'value'    => $o,
                'label'    => $this->t->t('websearch.order.' . $o),
                'selected' => $o === $cur,
            ];
        }
        return $out;
    }

    private function setLabels(): void
    {
        foreach ([
            'lbl_heading'     => 'websearch.heading',
            'lbl_intro'       => 'websearch.intro',
            'lbl_query'       => 'websearch.query_label',
            'lbl_submit'      => 'websearch.submit',
            'lbl_no_results'  => 'websearch.no_results',
            'lbl_images_note' => 'websearch.images.note',
            'lbl_unavailable' => 'websearch.unavailable',
            'lbl_prev'        => 'websearch.prev',
            'lbl_next'        => 'websearch.next',
            'lbl_per_page'    => 'websearch.per_page',
            'lbl_order'       => 'websearch.order_label',
            'lbl_time'        => 'websearch.time_label',
            'lbl_site_heading'   => 'websearch.site.heading',
            'lbl_site_pages'     => 'websearch.site.pages',
            'lbl_site_first'     => 'websearch.site.first',
            'lbl_site_last'      => 'websearch.site.last',
            'lbl_site_authority' => 'websearch.site.authority',
            'lbl_site_languages' => 'websearch.site.languages',
            'lbl_site_quality'   => 'websearch.site.quality',
            'lbl_site_prefs'     => 'websearch.site.prefs',
            'lbl_lens'           => 'websearch.lens.label',
            'lbl_explore'        => 'websearch.explore.link',
            'lbl_prefs'          => 'websearch.prefs.link',
            'lbl_submit_site'    => 'websearch.submit.link',
            'lbl_site_top'       => 'websearch.site.top',
            'lbl_site_inbound'   => 'websearch.site.inbound',
            'lbl_site_outbound'  => 'websearch.site.outbound',
            'lbl_site_partial'   => 'websearch.site.partial',
            'lbl_site_missing'   => 'websearch.site.missing',
            'lbl_site_search'    => 'websearch.site.search',
            'lbl_cached_heading' => 'websearch.cached.heading',
            'lbl_cached_original'=> 'websearch.cached.original',
            'lbl_cached_missing' => 'websearch.cached.missing',
            'lbl_cached_truncated' => 'websearch.cached.truncated',
            'lbl_link_cached'    => 'websearch.link.cached',
            'lbl_link_site'      => 'websearch.link.site',
        ] as $ctxKey => $tKey) {
            $this->ctx->set($ctxKey, $this->t->t($tKey), ContextScope::SHARED);
        }
    }
}
