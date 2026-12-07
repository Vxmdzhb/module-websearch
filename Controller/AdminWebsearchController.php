<?php
declare(strict_types=1);

namespace AstrX\WebSearch\Controller;

use AstrX\Admin\AdminPermission;
use AstrX\Admin\AuditLogger;
use AstrX\Auth\Gate;
use AstrX\Csrf\CsrfHandler;
use AstrX\Http\Request;
use AstrX\Http\Response;
use AstrX\I18n\Translator;
use AstrX\Kernel\AbstractController;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\Routing\UrlGenerator;
use AstrX\Session\FlashBag;
use AstrX\Session\PrgHandler;
use AstrX\Template\TemplateVars;
use AstrX\User\UserSession;
use AstrX\WebSearch\Personal\Lenses;
use AstrX\WebSearch\Personal\Submissions;
use AstrX\WebSearch\WebSearchClient;

/**
 * Admin → Web search, in four views (`?view=`):
 *
 *   - the overview: the crawler, the sites members suggested (approve one and
 *     it goes to the crawler's seed file through the engine, or reject it;
 *     forget a decision), the site's lenses, the index exchange;
 *   - `seeds`: the crawler's seed file, added to and taken from;
 *   - `index`: every site in the index and, for one site, its pages, each
 *     with a button that takes it out (out of every answer at once, and never
 *     crawled again);
 *   - `removed`: what was taken out, each with "Allow again".
 *
 * Under the admin root (ADMIN_ACCESS); forms through PRG with a CSRF token.
 */
final class AdminWebsearchController extends AbstractController
{
    private const string FORM = 'admin_websearch';
    private const array VIEWS = ['', 'seeds', 'index', 'removed'];
    private const int PER_PAGE = 50;

    public function __construct(
        DiagnosticsCollector             $collector,
        private readonly TemplateVars    $ctx,
        private readonly Request         $request,
        private readonly Gate            $gate,
        private readonly UserSession     $session,
        private readonly Submissions     $submissions,
        private readonly Lenses          $lenses,
        private readonly WebSearchClient $client,
        private readonly CsrfHandler     $csrf,
        private readonly PrgHandler      $prg,
        private readonly UrlGenerator    $urlGen,
        private readonly Translator      $t,
        private readonly FlashBag        $flash,
        private readonly AuditLogger     $audit,
    ) {
        parent::__construct($collector);
    }

    /** @return Result<mixed> */
    public function handle(): Result
    {
        $this->t->load('WebSearch');
        if ($this->gate->cannot(AdminPermission::ACCESS)) {
            http_response_code(403);
            $this->ctx->set('admin_forbidden', true);
            $this->ctx->set('forbidden_message', $this->t->t('admin.forbidden'));
            return $this->ok();
        }
        $this->ctx->set('admin_forbidden', false);
        $selfUrl = $this->urlGen->toPage($this->t->t('WORDING_ADMIN_WEBSEARCH'));

        $prgToken = $this->request->query()->get($this->prg->tokenQueryKey());
        if (is_string($prgToken) && $prgToken !== '') {
            $back = $this->processPost($this->prg->pull($prgToken) ?? []);
            Response::redirect($back !== '' ? $back : $selfUrl)->send()->drainTo($this->collector);
            exit;
        }

        $view = self::queryStr($this->request, 'view');
        $view = in_array($view, self::VIEWS, true) ? $view : '';
        $this->ctx->set('form_action', $selfUrl);
        $this->ctx->set('prg_id', $this->prg->createId($selfUrl));
        $this->ctx->set('csrf_token', $this->csrf->generate(self::FORM));
        $this->tabs($view);
        $this->labels();
        if ($view !== '') {
            match ($view) {
                'seeds'   => $this->seedsView(),
                'index'   => $this->indexView(),
                default   => $this->removedView(),
            };
            return $this->ok();
        }

        $editId = self::queryInt($this->request, 'lens', 0);
        $editing = ['id' => 0, 'name' => '', 'description' => '', 'rules' => ''];
        $site = [];
        foreach ($this->lenses->site() as $l) {
            $site[] = $l + ['edit_url' => $this->urlGen->toPage($this->t->t('WORDING_ADMIN_WEBSEARCH'), ['lens' => $l['id']])];
            if ($l['id'] === $editId) {
                $editing = $l;
            }
        }
        $status = fn(string $s): string => $this->t->t('websearch.submit.status.' . $s);
        $pending = array_map(static fn(array $s): array => $s + ['has_note' => $s['note'] !== ''], $this->submissions->pending());
        $reviewed = array_map(fn(array $s): array => $s + ['status_label' => $status($s['status'])], $this->submissions->reviewed());
        $crawl = $this->crawlerView();
        $reviewed = $this->withIndexState($reviewed, $crawl);

        $this->ctx->set('pending', $pending);
        $this->ctx->set('has_pending', $pending !== []);
        $this->ctx->set('reviewed', $reviewed);
        $this->ctx->set('has_reviewed', $reviewed !== []);
        $this->ctx->set('site_lenses', $site);
        $this->ctx->set('has_site_lenses', $site !== []);
        $this->ctx->set('edit_lens_id', $editing['id']);
        $this->ctx->set('edit_lens_name', $editing['name']);
        $this->ctx->set('edit_lens_description', $editing['description']);
        $this->ctx->set('edit_lens_rules', $editing['rules']);
        $this->ctx->set('is_editing_lens', $editing['id'] > 0);
        $this->exchangeView();
        return $this->ok();
    }

    /** The labels every view uses. */
    private function labels(): void
    {
        foreach ([
            'lbl_crawler'        => 'admin.websearch.crawler',
            'lbl_crawl_now'      => 'admin.websearch.crawl_now',
            'lbl_crawler_hosts'  => 'admin.websearch.crawler.hosts',
            'lbl_crawler_host'   => 'admin.websearch.crawler.host',
            'lbl_crawler_errors' => 'admin.websearch.crawler.errors',
            'lbl_crawler_robots' => 'admin.websearch.crawler.robots',
            'lbl_crawler_example'=> 'admin.websearch.crawler.example',
            'lbl_in_index'       => 'admin.websearch.in_index',
            'lbl_heading'        => 'admin.websearch.heading',
            'lbl_intro'          => 'admin.websearch.intro',
            'lbl_pending'        => 'admin.websearch.pending',
            'lbl_pending_none'   => 'admin.websearch.pending_none',
            'lbl_reviewed'       => 'admin.websearch.reviewed',
            'lbl_url'            => 'websearch.submit.url',
            'lbl_note'           => 'websearch.submit.note',
            'lbl_by'             => 'admin.websearch.by',
            'lbl_when'           => 'websearch.submit.when',
            'lbl_status'         => 'websearch.submit.status_label',
            'lbl_approve'        => 'admin.websearch.approve',
            'lbl_reject'         => 'admin.websearch.reject',
            'lbl_lenses'         => 'admin.websearch.lenses',
            'lbl_lenses_intro'   => 'admin.websearch.lenses_intro',
            'lbl_lens_name'      => 'websearch.lens.name',
            'lbl_lens_desc'      => 'websearch.lens.description',
            'lbl_lens_rules'     => 'websearch.lens.rules',
            'lbl_lens_rules_help'=> 'websearch.lens.rules_help',
            'lbl_lens_save'      => 'websearch.lens.save',
            'lbl_lens_new'       => 'websearch.lens.new',
            'lbl_lens_edit'      => 'websearch.lens.edit',
            'lbl_lens_delete'    => 'websearch.lens.delete',
            'lbl_exchange'       => 'admin.websearch.exchange',
            'lbl_exchange_intro' => 'admin.websearch.exchange_intro',
            'lbl_exchange_key'   => 'admin.websearch.exchange_key',
            'lbl_exchange_off'   => 'admin.websearch.exchange_off',
            'lbl_exchange_down'  => 'admin.websearch.exchange_down',
            'lbl_peers'          => 'admin.websearch.peers',
            'lbl_peers_none'     => 'admin.websearch.peers_none',
            'lbl_peer_name'      => 'admin.websearch.peer_name',
            'lbl_peer_key'       => 'admin.websearch.peer_key',
            'lbl_peer_docs'      => 'admin.websearch.peer_docs',
            'lbl_peer_last_ok'   => 'admin.websearch.peer_last_ok',
            'lbl_peer_error'     => 'admin.websearch.peer_error',
            'lbl_peers_how'      => 'admin.websearch.peers_how',
            'lbl_forget'         => 'admin.websearch.forget',
            'lbl_seeds'          => 'admin.websearch.seeds',
            'lbl_seeds_intro'    => 'admin.websearch.seeds.intro',
            'lbl_seeds_none'     => 'admin.websearch.seeds.none',
            'lbl_seeds_add'      => 'admin.websearch.seeds.add',
            'lbl_seeds_add_hint' => 'admin.websearch.seeds.add_hint',
            'lbl_seeds_add_go'   => 'admin.websearch.seeds.add_go',
            'lbl_remove_seed'    => 'admin.websearch.seeds.remove',
            'lbl_index'          => 'admin.websearch.index',
            'lbl_index_intro'    => 'admin.websearch.index.intro',
            'lbl_index_none'     => 'admin.websearch.index.none',
            'lbl_index_filter'   => 'admin.websearch.index.filter',
            'lbl_index_sort'     => 'admin.websearch.index.sort',
            'lbl_sort_pages'     => 'admin.websearch.index.sort_pages',
            'lbl_sort_host'      => 'admin.websearch.index.sort_host',
            'lbl_index_go'       => 'admin.websearch.index.go',
            'lbl_col_site'       => 'admin.websearch.index.site',
            'lbl_col_pages'      => 'admin.websearch.index.pages',
            'lbl_col_fetched'    => 'admin.websearch.index.fetched',
            'lbl_col_page'       => 'admin.websearch.index.page',
            'lbl_col_http'       => 'admin.websearch.index.http',
            'lbl_show_pages'     => 'admin.websearch.index.show_pages',
            'lbl_remove_site'    => 'admin.websearch.index.remove_site',
            'lbl_remove_page'    => 'admin.websearch.index.remove_page',
            'lbl_all_sites'      => 'admin.websearch.index.all_sites',
            'lbl_prev'           => 'admin.websearch.index.prev',
            'lbl_next'           => 'admin.websearch.index.next',
            'lbl_removed'        => 'admin.websearch.removed',
            'lbl_removed_intro'  => 'admin.websearch.removed.intro',
            'lbl_removed_none'   => 'admin.websearch.removed.none',
            'lbl_removed_sites'  => 'admin.websearch.removed.sites',
            'lbl_removed_pages'  => 'admin.websearch.removed.pages',
            'lbl_allow'          => 'admin.websearch.removed.allow',
            'lbl_engine_down'    => 'admin.websearch.engine_down',
        ] as $ctxKey => $tKey) {
            $this->ctx->set($ctxKey, $this->t->t($tKey));
        }
    }

    /** The links between the four views. */
    private function tabs(string $view): void
    {
        $tabs = [];
        foreach (self::VIEWS as $v) {
            $tabs[] = [
                'url'     => $this->viewUrl($v),
                'label'   => $this->t->t('admin.websearch.view.' . ($v === '' ? 'overview' : $v)),
                'current' => $v === $view,
            ];
        }
        $this->ctx->set('view_tabs', $tabs);
        foreach (self::VIEWS as $v) {
            $this->ctx->set('view_' . ($v === '' ? 'overview' : $v), $v === $view);
        }
    }

    /**
     * This page in one view. Every argument goes through the URL generator,
     * which encodes it; only known views and clean hosts get here.
     *
     * @param array<string,string|int> $args
     */
    private function viewUrl(string $view, array $args = []): string
    {
        $args = array_filter($args, static fn(string|int $v): bool => $v !== '' && $v !== 0 && $v !== 1);
        return $this->urlGen->toPage($this->t->t('WORDING_ADMIN_WEBSEARCH'), ($view !== '' ? ['view' => $view] : []) + $args);
    }

    /** The seed file, each line with a button that takes it out. */
    private function seedsView(): void
    {
        $seeds = $this->client->seeds();
        $this->ctx->set('engine_down', !$seeds['ok']);
        $rows = array_map(static fn(string $u): array => ['url' => $u], $seeds['seeds']);
        $this->ctx->set('seed_rows', $rows);
        $this->ctx->set('has_seed_rows', $rows !== []);
        $this->ctx->set('seed_count', count($rows));
    }

    /** Every site in the index, or one site's pages; each can be taken out. */
    private function indexView(): void
    {
        $host  = WebSearchClient::host(self::queryStr($this->request, 'host'));
        $q     = mb_substr(trim(self::queryStr($this->request, 'q')), 0, 200);
        $sort  = self::queryStr($this->request, 'sort') === 'host' ? 'host' : 'pages';
        $page  = max(1, min(10000, self::queryInt($this->request, 'p', 1)));
        $this->ctx->set('index_host', $host);
        $this->ctx->set('index_q', $q);
        $this->ctx->set('index_sort_host', $sort === 'host');
        $this->ctx->set('index_of_host', $host !== '');
        $this->ctx->set('index_all_url', $this->viewUrl('index'));
        $this->ctx->set('back_view', 'index');
        $this->ctx->set('back_host', $host);
        $this->ctx->set('back_q', $q);
        $this->ctx->set('back_page', $page);
        $when = static fn(int $t): string => $t > 0 ? gmdate('Y-m-d H:i', $t) : '—';
        if ($host !== '') {
            $r = $this->client->pages($host, $q, $page, self::PER_PAGE);
            $rows = array_map(static fn(array $p): array => [
                'url' => $p['url'], 'href' => $p['href'], 'title' => $p['title'] !== '' ? $p['title'] : '—',
                'fetched' => $when($p['fetched_at']), 'status' => $p['status'] > 0 ? (string) $p['status'] : '—',
            ], $r['pages']);
            $this->ctx->set('page_rows', $rows);
            $this->ctx->set('has_page_rows', $rows !== []);
            $args = ['host' => $host, 'q' => $q];
        } else {
            $r = $this->client->hosts($q, $sort, $page, self::PER_PAGE);
            $rows = [];
            foreach ($r['hosts'] as $h) {
                $rows[] = ['host' => $h['host'], 'pages' => $h['pages'], 'fetched' => $when($h['last_fetched']),
                           'pages_url' => $this->viewUrl('index', ['host' => $h['host']])];
            }
            $this->ctx->set('host_rows', $rows);
            $this->ctx->set('has_host_rows', $rows !== []);
            $args = ['q' => $q, 'sort' => $sort === 'host' ? 'host' : ''];
        }
        $this->ctx->set('engine_down', !$r['ok']);
        $pages = max(1, (int) ceil($r['total'] / self::PER_PAGE));
        $this->ctx->set('index_total', $r['total']);
        $this->ctx->set('index_summary', $this->t->t($host !== '' ? 'admin.websearch.index.n_pages' : 'admin.websearch.index.n_sites', [
            'count' => number_format($r['total']), 'page' => (string) min($page, $pages), 'pages' => (string) $pages,
        ]));
        $this->ctx->set('prev_url', $page > 1 ? $this->viewUrl('index', $args + ['p' => $page - 1]) : '');
        $this->ctx->set('next_url', $page < $pages ? $this->viewUrl('index', $args + ['p' => $page + 1]) : '');
        $this->ctx->set('has_prev', $page > 1);
        $this->ctx->set('has_next', $page < $pages);
    }

    /** What was taken out, each with "Allow again". */
    private function removedView(): void
    {
        $x = $this->client->excluded();
        $this->ctx->set('engine_down', !$x['ok']);
        $hosts = array_map(static fn(string $h): array => ['value' => $h], $x['hosts']);
        $urls  = array_map(static fn(string $u): array => ['value' => $u], $x['urls']);
        $this->ctx->set('removed_hosts', $hosts);
        $this->ctx->set('removed_urls', $urls);
        $this->ctx->set('has_removed_hosts', $hosts !== []);
        $this->ctx->set('has_removed_urls', $urls !== []);
        $this->ctx->set('has_removed', $hosts !== [] || $urls !== []);
    }

    /**
     * Where a form in the index view goes back to: the same view, site, filter
     * and page, rebuilt from what was posted (never a posted URL).
     *
     * @param array<string,mixed> $posted
     */
    private function backTo(array $posted): string
    {
        $view = self::mStr($posted, 'back_view', '');
        if (!in_array($view, self::VIEWS, true)) {
            return '';
        }
        return $this->viewUrl($view, [
            'host' => WebSearchClient::host(self::mStr($posted, 'back_host', '')),
            'q'    => mb_substr(trim(self::mStr($posted, 'back_q', '')), 0, 200),
            'p'    => max(1, min(10000, self::mInt($posted, 'back_page', 1))),
        ]);
    }

    /**
     * The crawler: what its last run did, as the engine reports it, in one
     * line, and the sites whose pages failed, with why.
     *
     * @return array{ok:bool, old:bool, seeds:int|null, requested:int|null, last:array{started:int, finished:int, running:bool, error:string,
     *               seeded:int, fetched:int, indexed:int, errors:int, robots_blocked:int, unchanged:int, docs:int, https_via:string|null,
     *               problems:list<array{host:string, errors:int, robots:int, example_url:string, example:string}>}|null}
     */
    private function crawlerView(): array
    {
        $c = $this->client->crawl();
        $date = static fn(int $ts): string => $ts > 0 ? date('Y-m-d H:i', $ts) : '';
        $lines = [];
        $problem = true;
        $last = $c['last'];
        if ($c['old']) {
            $lines[] = $this->t->t('admin.websearch.crawler.old');
        } elseif (!$c['ok']) {
            $lines[] = $this->t->t('admin.websearch.crawler.down');
        } elseif ($last === null) {
            $lines[] = $this->t->t('admin.websearch.crawler.never');
        } elseif ($last['running'] && $last['started'] < time() - 6 * 3600) {
            $lines[] = $this->t->t('admin.websearch.crawler.stuck', ['started' => $date($last['started'])]);
        } elseif ($last['running']) {
            $lines[] = $this->t->t('admin.websearch.crawler.running', ['started' => $date($last['started'])]);
            $problem = false;
        } elseif ($last['error'] !== '') {
            $lines[] = $this->t->t('admin.websearch.crawler.failed', ['finished' => $date($last['finished']), 'error' => $last['error']]);
        } else {
            $lines[] = $this->t->t('admin.websearch.crawler.last', [
                'finished' => $date($last['finished']),
                'took'     => self::took($last['finished'] - $last['started']),
                'fetched'  => (string) $last['fetched'],
                'indexed'  => (string) $last['indexed'],
                'errors'   => (string) $last['errors'],
                'robots'   => (string) $last['robots_blocked'],
                'docs'     => number_format($last['docs']),
            ]);
            // A run that fetched nothing at all is the thing to look at.
            $problem = $last['fetched'] === 0;
        }
        if ($last !== null && $last['https_via'] === '') {
            // The likeliest reason for "nothing gets in": every https:// page failed.
            $lines[] = $this->t->t('admin.websearch.crawler.no_curl');
            $problem = true;
        } elseif ($last !== null && $last['https_via'] !== null) {
            $lines[] = $this->t->t('admin.websearch.crawler.https', ['curl' => $last['https_via']]);
        }
        if ($c['ok'] && $c['seeds'] !== null) {
            $lines[] = $this->t->t('admin.websearch.crawler.seeds', ['count' => (string) $c['seeds']]);
        }
        $requested = $c['requested'];
        if ($requested !== null) {
            // Asked for, and nothing has started since: the server has no path
            // unit on the request (its infra is older than this page).
            $unheard = $requested < time() - 180 && ($last === null || $last['started'] < $requested);
            $lines[] = $this->t->t($unheard ? 'admin.websearch.crawler.unheard' : 'admin.websearch.crawler.requested',
                ['requested' => $date($requested)]);
            $problem = $problem || $unheard;
        }
        $this->ctx->set('can_crawl_now', $c['ok'] && $requested === null);
        $this->ctx->set('crawler_lines', array_map(static fn(string $l): array => ['text' => $l], $lines));
        $this->ctx->set('crawler_problem', $problem);
        $this->ctx->set('crawler_how', $this->t->t('admin.websearch.crawler.how'));
        $hosts = $last['problems'] ?? [];
        $this->ctx->set('crawler_hosts', $hosts);
        $this->ctx->set('has_crawler_hosts', $hosts !== []);
        return $c;
    }

    /** A run's length: seconds under a minute, else minutes, else hours and minutes. */
    private static function took(int $secs): string
    {
        $secs = max(0, $secs);
        if ($secs < 60) {
            return $secs . ' s';
        }
        if ($secs < 3600) {
            return (int) round($secs / 60) . ' min';
        }
        return intdiv($secs, 3600) . ' h ' . (int) round(($secs % 3600) / 60) . ' min';
    }

    /**
     * Each approved suggestion with whether its site is in the index yet: how
     * many pages, or, when there are none, why if the last crawl says. Asks the
     * engine about the 15 most recent approved sites only.
     *
     * @param list<array<string,mixed>> $reviewed
     * @param array{ok:bool, old:bool, seeds:int|null, requested:int|null, last:array{problems:list<array{host:string, errors:int, robots:int, example_url:string, example:string}>}|null} $crawl
     * @return list<array<string,mixed>>
     */
    private function withIndexState(array $reviewed, array $crawl): array
    {
        $why = [];
        foreach ($crawl['last']['problems'] ?? [] as $p) {
            $why[$p['host']] = $p['example'];
        }
        $asked = 0;
        foreach ($reviewed as $i => $row) {
            $reviewed[$i]['index_state'] = '';
            // An engine from before the report still answers for its sites.
            if (($row['status'] ?? '') !== 'approved' || (!$crawl['ok'] && !$crawl['old']) || $asked >= 15) {
                continue;
            }
            $url  = is_string($row['url'] ?? null) ? $row['url'] : '';
            $host = WebSearchClient::host((string) parse_url($url, PHP_URL_HOST));
            if ($host === '') {
                continue;
            }
            $asked++;
            $site = $this->client->site($host);
            if ($site['found'] && $site['pages'] > 0) {
                $reviewed[$i]['index_state'] = $this->t->t('admin.websearch.in_index.pages', ['count' => (string) $site['pages']]);
            } elseif (isset($why[$host]) && $why[$host] !== '') {
                $reviewed[$i]['index_state'] = $this->t->t('admin.websearch.in_index.failed', ['why' => $why[$host]]);
            } else {
                $reviewed[$i]['index_state'] = $this->t->t('admin.websearch.in_index.not_yet');
            }
        }
        return $reviewed;
    }

    /** Index exchange: the key to give peers, and what each peer sent. */
    private function exchangeView(): void
    {
        $x = $this->client->exchange();
        $when = static fn (int $t): string => $t > 0 ? gmdate('Y-m-d H:i', $t) . ' UTC' : '—';
        $peers = [];
        foreach ($x['peers'] as $p) {
            $peers[] = ['name' => $p['name'], 'key' => $p['key'], 'key_short' => substr($p['key'], 0, 16) . '…',
                        'url' => $p['url'], 'docs' => $p['docs'], 'last_ok' => $when($p['last_ok']),
                        'error' => $p['last_error'], 'has_error' => $p['last_error'] !== ''];
        }
        $this->ctx->set('exchange_down', !$x['ok']);
        $this->ctx->set('exchange_key', $x['key']);
        $this->ctx->set('exchange_publishing', $x['ok'] && $x['publishing'] && $x['key'] !== '');
        $this->ctx->set('exchange_peers', $peers);
        $this->ctx->set('has_exchange_peers', $peers !== []);
    }

    /**
     * @param array<string,mixed> $posted
     * @return string where to go next ('' for this page)
     */
    private function processPost(array $posted): string
    {
        $csrf = $this->csrf->verify(self::FORM, self::mStr($posted, '_csrf', ''));
        if (!$csrf->isOk()) {
            $csrf->drainTo($this->collector);
            return '';
        }
        $me = $this->session->userId();
        switch (self::mStr($posted, 'action', '')) {
            case 'approve':
            case 'reject':
                $id = self::mInt($posted, 'id', 0);
                $sub = $this->submissions->find($id);
                if ($sub === null || $sub['status'] !== 'pending') {
                    $this->flash->set('error', $this->t->t('admin.websearch.not_pending'));
                    return '';
                }
                $approve = self::mStr($posted, 'action', '') === 'approve';
                if ($approve) {
                    // Seed first: an approval the crawler never hears of would mislead.
                    $seeded = $this->client->seed([$sub['url']]);
                    if (!$seeded['ok']) {
                        $this->flash->set('error', $this->t->t('admin.websearch.seed_failed'));
                        return '';
                    }
                    if ($seeded['refused'] !== []) {
                        $this->flash->set('error', $this->t->t('admin.websearch.seed_refused'));
                        return '';
                    }
                }
                if ($this->submissions->decide($id, $me, $approve)) {
                    // An approved site is crawled now, not within the hour.
                    $crawling = $approve && $this->client->crawlNow()['ok'];
                    $this->flash->set('success', $this->t->t($approve
                        ? ($crawling ? 'admin.websearch.approved_crawling' : 'admin.websearch.approved')
                        : 'admin.websearch.rejected'));
                    $this->audit->log($approve ? 'websearch.submission.approve' : 'websearch.submission.reject',
                        'websearch_submission')->drainTo($this->collector);
                }
                return '';
            case 'crawl_now':
                $r = $this->client->crawlNow();
                $this->flash->set($r['ok'] ? 'success' : 'error', $this->t->t(match (true) {
                    !$r['ok']     => 'admin.websearch.crawl_now.failed',
                    $r['already'] => 'admin.websearch.crawl_now.already',
                    default       => 'admin.websearch.crawl_now.asked',
                }));
                if ($r['ok'] && !$r['already']) {
                    $this->audit->log('websearch.crawl_now', 'websearch')->drainTo($this->collector);
                }
                return '';
            case 'forget':
                $id = self::mInt($posted, 'id', 0);
                $sub = $this->submissions->find($id);
                if ($sub === null || $sub['status'] === 'pending') {
                    $this->flash->set('error', $this->t->t('admin.websearch.not_pending'));
                    return '';
                }
                // An approved site leaves the seed file too; what was fetched
                // stays until it is taken out of the index.
                if ($sub['status'] === 'approved' && !$this->client->removeSeeds([$sub['url']])['ok']) {
                    $this->flash->set('error', $this->t->t('admin.websearch.engine_down'));
                    return '';
                }
                if ($this->submissions->forget($id)) {
                    $this->flash->set('success', $this->t->t($sub['status'] === 'approved'
                        ? 'admin.websearch.forgotten_seed' : 'admin.websearch.forgotten'));
                    $this->audit->log('websearch.submission.forget', 'websearch_submission')->drainTo($this->collector);
                }
                return '';
            case 'add_seeds':
                $urls = [];
                foreach (preg_split('/\R/u', self::mStr($posted, 'urls', '')) ?: [] as $line) {
                    $line = trim($line);
                    if ($line !== '' && !str_starts_with($line, '#')) {
                        $urls[$line] = true;
                    }
                }
                $urls = array_map('strval', array_keys($urls));
                if ($urls === [] || count($urls) > 100) {
                    $this->flash->set('error', $this->t->t('admin.websearch.seeds.bad_count'));
                    return $this->viewUrl('seeds');
                }
                $r = $this->client->seed($urls);
                if (!$r['ok']) {
                    $this->flash->set('error', $this->t->t('admin.websearch.engine_down'));
                    return $this->viewUrl('seeds');
                }
                $crawling = $r['queued'] !== [] && $this->client->crawlNow()['ok'];
                $this->flash->set($r['queued'] !== [] ? 'success' : 'error', $this->t->t('admin.websearch.seeds.added', [
                    'queued' => (string) count($r['queued']), 'known' => (string) count($r['known']),
                    'refused' => (string) count($r['refused']),
                ]) . ($crawling ? ' ' . $this->t->t('admin.websearch.seeds.crawling') : ''));
                $this->audit->log('websearch.seeds.add', 'websearch', sprintf('queued=%d known=%d refused=%d',
                    count($r['queued']), count($r['known']), count($r['refused'])))->drainTo($this->collector);
                return $this->viewUrl('seeds');
            case 'remove_seed':
                $r = $this->client->removeSeeds([mb_substr(self::mStr($posted, 'url', ''), 0, 2000)]);
                $this->flash->set($r['ok'] ? 'success' : 'error', $this->t->t(match (true) {
                    !$r['ok']          => 'admin.websearch.engine_down',
                    $r['removed'] > 0  => 'admin.websearch.seeds.removed',
                    default            => 'admin.websearch.seeds.not_there',
                }));
                if ($r['removed'] > 0) {
                    $this->audit->log('websearch.seeds.remove', 'websearch')->drainTo($this->collector);
                }
                return $this->viewUrl('seeds');
            case 'exclude_host':
            case 'exclude_url':
            case 'allow_host':
            case 'allow_url':
                $action  = self::mStr($posted, 'action', '');
                $exclude = str_starts_with($action, 'exclude_');
                $kind    = str_ends_with($action, '_host') ? 'host' : 'url';
                $value   = self::mStr($posted, 'value', '');
                if ($kind === 'host') {
                    $value = WebSearchClient::host($value);
                }
                $r = $value === '' ? ['ok' => false, 'changed' => false, 'seeds_removed' => 0] : $this->client->exclude($kind, $value, $exclude);
                if (!$r['ok']) {
                    $this->flash->set('error', $this->t->t('admin.websearch.exclude_failed'));
                } else {
                    $this->flash->set('success', $this->t->t(match (true) {
                        $exclude && $kind === 'host' => 'admin.websearch.excluded_host',
                        $exclude                     => 'admin.websearch.excluded_url',
                        default                      => 'admin.websearch.allowed',
                    }, ['seeds' => (string) $r['seeds_removed']]));
                    if ($r['changed']) {
                        $this->audit->log($exclude ? 'websearch.exclude' : 'websearch.allow', 'websearch', $kind . ' ' . $value)
                            ->drainTo($this->collector);
                    }
                }
                return $this->backTo($posted);
            case 'save_lens':
                $id = self::mInt($posted, 'id', 0);
                $bad = $this->lenses->save($id, '', self::mStr($posted, 'name', ''), self::mStr($posted, 'description', ''),
                    self::mStr($posted, 'rules', ''));
                if ($bad === []) {
                    $this->flash->set('success', $this->t->t('websearch.lens.saved'));
                    $this->audit->log('websearch.lens.save', 'websearch_lens')->drainTo($this->collector);
                    return '';
                }
                $this->flash->set('error', $bad === [0]
                    ? $this->t->t('websearch.lens.failed', ['max' => Lenses::MAX_PER_MEMBER])
                    : $this->t->t('websearch.lens.bad_lines', ['lines' => implode(', ', $bad)]));
                return $id > 0 ? $this->urlGen->toPage($this->t->t('WORDING_ADMIN_WEBSEARCH'), ['lens' => $id]) : '';
            case 'delete_lens':
                $gone = $this->lenses->delete(self::mInt($posted, 'id', 0), '');
                $this->flash->set($gone ? 'success' : 'error',
                    $this->t->t($gone ? 'websearch.lens.deleted' : 'websearch.lens.failed', ['max' => Lenses::MAX_PER_MEMBER]));
                if ($gone) {
                    $this->audit->log('websearch.lens.delete', 'websearch_lens')->drainTo($this->collector);
                }
                return '';
        }
        return '';
    }
}
