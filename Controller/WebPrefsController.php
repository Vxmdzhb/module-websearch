<?php
declare(strict_types=1);

namespace AstrX\WebSearch\Controller;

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
use AstrX\WebSearch\Personal\SitePrefs;
use AstrX\Search\SearchSections;

/**
 * Search preferences (members): how the web search treats particular sites
 * for this account, and the member's own lenses.
 *
 *   - a site can be boosted, lowered, blocked or pinned; the rule applies to
 *     every web search the member makes, on the web search page and on the
 *     Search page's Web tab. `?host=` fills the form in (the "Personalize"
 *     link under a result).
 *   - a lens is a named list of such rules the member picks on the web
 *     search page when they want it; `?lens=<id>` opens one to edit. The
 *     site's own lenses are listed for reference.
 *
 * Forms post through PRG with a CSRF token. Guests are sent to the login page.
 */
final class WebPrefsController extends AbstractController
{
    private const string FORM = 'web_prefs';

    public function __construct(
        DiagnosticsCollector          $collector,
        private readonly TemplateVars $ctx,
        private readonly Request      $request,
        private readonly UserSession  $session,
        private readonly SitePrefs    $prefs,
        private readonly Lenses       $lenses,
        private readonly CsrfHandler  $csrf,
        private readonly PrgHandler   $prg,
        private readonly UrlGenerator $urlGen,
        private readonly Translator   $t,
        private readonly FlashBag     $flash,
        private readonly SearchSections $sections,
    ) {
        parent::__construct($collector);
    }

    /** @return Result<mixed> */
    public function handle(): Result
    {
        // Admin → Search can switch this section off.
        if (!$this->sections->isOn('web')) {
            return $this->notFound();
        }
        $this->t->load('WebSearch');
        if (!$this->session->isLoggedIn()) {
            Response::redirect($this->urlGen->toPage($this->t->t('WORDING_LOGIN')))->send()->drainTo($this->collector);
            exit;
        }
        $uid     = $this->session->userId();
        $selfUrl = $this->urlGen->toPage($this->t->t('WORDING_WEB_PREFS'));

        $prgToken = $this->request->query()->get($this->prg->tokenQueryKey());
        if (is_string($prgToken) && $prgToken !== '') {
            $back = $this->processPost($this->prg->pull($prgToken) ?? [], $uid);
            Response::redirect($back !== '' ? $back : $selfUrl)->send()->drainTo($this->collector);
            exit;
        }

        $actionLabel = fn(string $a): string => $this->t->t('websearch.prefs.action.' . $a);
        $rows = [];
        foreach ($this->prefs->list($uid) as $p) {
            $rows[] = ['host' => $p['host'], 'action' => $actionLabel($p['action']), 'created_at' => $p['created_at']];
        }
        $host = self::queryStr($this->request, 'host');
        $current = '';
        foreach ($this->prefs->list($uid) as $p) {
            if ($p['host'] === $host) {
                $current = $p['action'];
            }
        }
        $actions = [];
        foreach (SitePrefs::ACTIONS as $a) {
            $actions[] = ['value' => $a, 'label' => $actionLabel($a), 'selected' => $a === ($current ?: 'boost')];
        }

        $editId = self::queryInt($this->request, 'lens', 0);
        $own = [];
        $editing = ['id' => 0, 'name' => '', 'description' => '', 'rules' => ''];
        foreach ($this->lenses->ownedBy($uid) as $l) {
            $own[] = $l + ['edit_url' => $this->urlGen->toPage($this->t->t('WORDING_WEB_PREFS'), ['lens' => $l['id']]),
                           'use_url' => $this->urlGen->toPage($this->t->t('WORDING_WEBSEARCH'), ['lens' => $l['id']])];
            if ($l['id'] === $editId) {
                $editing = $l;
            }
        }
        $site = array_map(fn(array $l): array => $l + [
            'use_url' => $this->urlGen->toPage($this->t->t('WORDING_WEBSEARCH'), ['lens' => $l['id']]),
        ], $this->lenses->site());

        $this->ctx->set('form_action', $selfUrl);
        $this->ctx->set('prg_id', $this->prg->createId($selfUrl));
        $this->ctx->set('csrf_token', $this->csrf->generate(self::FORM));
        $this->ctx->set('pref_host', $host);
        $this->ctx->set('pref_actions', $actions);
        $this->ctx->set('prefs', $rows);
        $this->ctx->set('has_prefs', $rows !== []);
        $this->ctx->set('own_lenses', $own);
        $this->ctx->set('has_own_lenses', $own !== []);
        $this->ctx->set('site_lenses', $site);
        $this->ctx->set('has_site_lenses', $site !== []);
        $this->ctx->set('edit_lens_id', $editing['id']);
        $this->ctx->set('edit_lens_name', $editing['name']);
        $this->ctx->set('edit_lens_description', $editing['description']);
        $this->ctx->set('edit_lens_rules', $editing['rules']);
        $this->ctx->set('is_editing_lens', $editing['id'] > 0);
        $this->ctx->set('max_prefs', SitePrefs::MAX);
        foreach ([
            'lbl_heading'        => 'websearch.prefs.heading',
            'lbl_intro'          => 'websearch.prefs.intro',
            'lbl_sites'          => 'websearch.prefs.sites',
            'lbl_site'           => 'websearch.prefs.site',
            'lbl_action'         => 'websearch.prefs.action',
            'lbl_save'           => 'websearch.prefs.save',
            'lbl_remove'         => 'websearch.prefs.remove',
            'lbl_none'           => 'websearch.prefs.none',
            'lbl_actions_help'   => 'websearch.prefs.actions_help',
            'lbl_lenses'         => 'websearch.lens.heading',
            'lbl_lenses_intro'   => 'websearch.lens.intro',
            'lbl_lens_name'      => 'websearch.lens.name',
            'lbl_lens_desc'      => 'websearch.lens.description',
            'lbl_lens_rules'     => 'websearch.lens.rules',
            'lbl_lens_rules_help'=> 'websearch.lens.rules_help',
            'lbl_lens_save'      => 'websearch.lens.save',
            'lbl_lens_new'       => 'websearch.lens.new',
            'lbl_lens_edit'      => 'websearch.lens.edit',
            'lbl_lens_delete'    => 'websearch.lens.delete',
            'lbl_lens_use'       => 'websearch.lens.use',
            'lbl_lens_own'       => 'websearch.lens.own',
            'lbl_lens_site'      => 'websearch.lens.site',
            'lbl_lens_none_own'  => 'websearch.lens.none_own',
        ] as $ctxKey => $tKey) {
            $this->ctx->set($ctxKey, $this->t->t($tKey));
        }
        return $this->ok();
    }

    /**
     * @param array<string,mixed> $posted
     * @return string where to go next ('' for this page)
     */
    private function processPost(array $posted, string $uid): string
    {
        $csrf = $this->csrf->verify(self::FORM, self::mStr($posted, '_csrf', ''));
        if (!$csrf->isOk()) {
            $csrf->drainTo($this->collector);
            return '';
        }
        switch (self::mStr($posted, 'action', '')) {
            case 'set_pref':
                $why = $this->prefs->set($uid, self::mStr($posted, 'host', ''), self::mStr($posted, 'rule', ''));
                $this->flash->set($why === '' ? 'success' : 'error', $this->t->t(match ($why) {
                    ''      => 'websearch.prefs.saved',
                    'full'  => 'websearch.prefs.full',
                    'invalid' => 'websearch.prefs.invalid',
                    default => 'websearch.prefs.failed',
                }, ['max' => SitePrefs::MAX]));
                return '';
            case 'remove_pref':
                $gone = $this->prefs->remove($uid, self::mStr($posted, 'host', ''));
                $this->flash->set($gone ? 'success' : 'error', $this->t->t($gone ? 'websearch.prefs.removed' : 'websearch.prefs.failed'));
                return '';
            case 'save_lens':
                $id  = self::mInt($posted, 'id', 0);
                $bad = $this->lenses->save($id, $uid, self::mStr($posted, 'name', ''), self::mStr($posted, 'description', ''),
                    self::mStr($posted, 'rules', ''));
                if ($bad === []) {
                    $this->flash->set('success', $this->t->t('websearch.lens.saved'));
                    return '';
                }
                $this->flash->set('error', $bad === [0]
                    ? $this->t->t('websearch.lens.failed', ['max' => Lenses::MAX_PER_MEMBER])
                    : $this->t->t('websearch.lens.bad_lines', ['lines' => implode(', ', $bad)]));
                return $id > 0 ? $this->urlGen->toPage($this->t->t('WORDING_WEB_PREFS'), ['lens' => $id]) : '';
            case 'delete_lens':
                $gone = $this->lenses->delete(self::mInt($posted, 'id', 0), $uid);
                $this->flash->set($gone ? 'success' : 'error', $this->t->t($gone ? 'websearch.lens.deleted' : 'websearch.lens.failed',
                    ['max' => Lenses::MAX_PER_MEMBER]));
                return '';
        }
        return '';
    }
}
