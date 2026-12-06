<?php
declare(strict_types=1);

namespace AstrX\WebSearch\Controller;

use AstrX\Auth\Gate;
use AstrX\Http\Request;
use AstrX\I18n\Translator;
use AstrX\Kernel\AbstractController;
use AstrX\Page\PagePermission;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\Routing\UrlGenerator;
use AstrX\Template\TemplateVars;
use AstrX\WebSearch\WebSearchClient;
use AstrX\Search\SearchSections;

/**
 * Explore: a random handful of the sites in the web index, small and clean
 * ones first, for wandering instead of searching. `?seed=` picks the sample,
 * so a page can be shared; "Show me others" draws a new one.
 */
final class WebExploreController extends AbstractController
{
    private const int COUNT = 24;

    public function __construct(
        DiagnosticsCollector            $collector,
        private readonly TemplateVars   $ctx,
        private readonly Request        $request,
        private readonly Gate           $gate,
        private readonly Translator     $t,
        private readonly UrlGenerator   $urlGen,
        private readonly WebSearchClient $client,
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
        if ($this->gate->cannot(PagePermission::VIEW)) {
            return $this->notFound();
        }
        $seed = self::queryInt($this->request, 'seed', 0);
        if ($seed <= 0) {
            $seed = random_int(1, 2_000_000_000);
        }
        $r = $this->client->explore(self::COUNT, $seed);
        $slug = $this->t->t('WORDING_WEBSEARCH');
        $sites = array_map(fn(array $s): array => [
            'title'       => $s['title'] !== '' ? $s['title'] : $s['host'],
            'host'        => $s['host'],
            'href'        => $s['href'],
            'description' => $s['description'],
            'pages'       => $this->t->t('websearch.explore.pages', ['count' => $s['pages']]),
            'site_url'    => $this->urlGen->toPage($slug, ['site' => $s['host']]),
            'cached_url'  => $this->urlGen->toPage($slug, ['cached' => $s['url']]),
        ], $r['sites']);

        $self = $this->t->t('WORDING_WEB_EXPLORE');
        $this->ctx->set('explore_unavailable', !$r['ok']);
        $this->ctx->set('explore_sites', $sites);
        $this->ctx->set('explore_empty', $r['ok'] && $sites === []);
        $this->ctx->set('again_url', $this->urlGen->toPage($self, ['seed' => random_int(1, 2_000_000_000)]));
        $this->ctx->set('permalink', $this->urlGen->toPage($self, ['seed' => $seed]));
        $this->ctx->set('search_url', $this->urlGen->toPage($slug));
        foreach ([
            'lbl_heading'     => 'websearch.explore.heading',
            'lbl_intro'       => 'websearch.explore.intro',
            'lbl_again'       => 'websearch.explore.again',
            'lbl_permalink'   => 'websearch.explore.permalink',
            'lbl_empty'       => 'websearch.explore.empty',
            'lbl_unavailable' => 'websearch.unavailable',
            'lbl_site'        => 'websearch.link.site',
            'lbl_cached'      => 'websearch.link.cached',
            'lbl_search'      => 'websearch.heading',
        ] as $ctxKey => $tKey) {
            $this->ctx->set($ctxKey, $this->t->t($tKey));
        }
        return $this->ok();
    }
}
