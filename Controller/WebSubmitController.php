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
use AstrX\WebSearch\Personal\Submissions;
use AstrX\Search\SearchSections;

/**
 * Submit a site (members): suggest a clear-web site for the index, with a
 * note. An admin reviews it in Admin → Web search; once approved the crawler
 * picks it up on its next run. The member sees what became of their
 * suggestions. .onion addresses belong to the onion search's own form.
 */
final class WebSubmitController extends AbstractController
{
    private const string FORM = 'web_submit';

    public function __construct(
        DiagnosticsCollector          $collector,
        private readonly TemplateVars $ctx,
        private readonly Request      $request,
        private readonly UserSession  $session,
        private readonly Submissions  $submissions,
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
        $selfUrl = $this->urlGen->toPage($this->t->t('WORDING_WEB_SUBMIT'));

        $prgToken = $this->request->query()->get($this->prg->tokenQueryKey());
        if (is_string($prgToken) && $prgToken !== '') {
            $posted = $this->prg->pull($prgToken) ?? [];
            $csrf = $this->csrf->verify(self::FORM, self::mStr($posted, '_csrf', ''));
            if ($csrf->isOk()) {
                $why = $this->submissions->submit($uid, self::mStr($posted, 'url', ''), self::mStr($posted, 'note', ''));
                $this->flash->set($why === '' ? 'success' : 'error', $this->t->t('websearch.submit.result.' . ($why ?: 'ok'),
                    ['max' => Submissions::MAX_PENDING]));
            } else {
                $csrf->drainTo($this->collector);
            }
            Response::redirect($selfUrl)->send()->drainTo($this->collector);
            exit;
        }

        $rows = array_map(fn(array $s): array => [
            'url'        => $s['url'],
            'note'       => $s['note'],
            'created_at' => $s['created_at'],
            'status'     => $this->t->t('websearch.submit.status.' . $s['status']),
        ], $this->submissions->ofUser($uid));

        $this->ctx->set('form_action', $selfUrl);
        $this->ctx->set('prg_id', $this->prg->createId($selfUrl));
        $this->ctx->set('csrf_token', $this->csrf->generate(self::FORM));
        $this->ctx->set('submissions', $rows);
        $this->ctx->set('has_submissions', $rows !== []);
        foreach ([
            'lbl_heading'  => 'websearch.submit.heading',
            'lbl_intro'    => 'websearch.submit.intro',
            'lbl_url'      => 'websearch.submit.url',
            'lbl_note'     => 'websearch.submit.note',
            'lbl_note_hint'=> 'websearch.submit.note_hint',
            'lbl_send'     => 'websearch.submit.send',
            'lbl_mine'     => 'websearch.submit.mine',
            'lbl_none'     => 'websearch.submit.none',
            'lbl_status'   => 'websearch.submit.status_label',
            'lbl_when'     => 'websearch.submit.when',
        ] as $ctxKey => $tKey) {
            $this->ctx->set($ctxKey, $this->t->t($tKey));
        }
        return $this->ok();
    }
}
