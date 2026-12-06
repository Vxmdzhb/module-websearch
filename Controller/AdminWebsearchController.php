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
 * Admin → Web search:
 *
 *   - the sites members suggested: approve one and it goes to the crawler's
 *     seed file through the engine (crawled on its next run), or reject it;
 *   - the site's lenses, offered to every visitor on the web search page.
 *
 * Under the admin root (ADMIN_ACCESS); forms through PRG with a CSRF token.
 */
final class AdminWebsearchController extends AbstractController
{
    private const string FORM = 'admin_websearch';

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

        $this->ctx->set('form_action', $selfUrl);
        $this->ctx->set('prg_id', $this->prg->createId($selfUrl));
        $this->ctx->set('csrf_token', $this->csrf->generate(self::FORM));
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
        ] as $ctxKey => $tKey) {
            $this->ctx->set($ctxKey, $this->t->t($tKey));
        }
        return $this->ok();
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
