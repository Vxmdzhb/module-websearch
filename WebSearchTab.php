<?php
declare(strict_types=1);

namespace AstrX\WebSearch;

use AstrX\I18n\Translator;
use AstrX\Routing\UrlGenerator;
use AstrX\Search\Tab\SearchHit;
use AstrX\Search\Tab\SearchTab;
use AstrX\Search\Tab\SearchTabPage;
use AstrX\Search\Tab\SearchTabStatus;
use AstrX\WebSearch\Controller\WebSearchController;
use AstrX\WebSearch\Personal\Personalizer;

/**
 * The Search page's "Web" tab: The web, through the websearch engine. The client has already cleaned every
 * field and reduced each link to http(s).
 */
final class WebSearchTab implements SearchTab, SearchTabStatus
{
    public function __construct(
        private readonly WebSearchClient $client,
        private readonly Translator $t,
        private readonly UrlGenerator $urlGen,
        private readonly Personalizer $personal,
    ) {}

    public function key(): string
    {
        return 'web';
    }

    public function label(): string
    {
        $this->t->load('WebSearch');
        return $this->t->t('websearch.tab');
    }

    public function order(): int
    {
        return 10;
    }

    public function search(string $query, int $page): SearchTabPage
    {
        $this->t->load('WebSearch');
        $slug = $this->t->t('WORDING_WEBSEARCH');
        $more = $this->urlGen->toPage($slug, ['q' => $query]);
        // The visitor's own site preferences apply here too (lenses are picked
        // on the web search page itself).
        $resp = $this->client->search($query, $page, operators: $this->personal->operators(null));
        $member = $this->personal->userId() !== '';
        if (!$resp['ok']) {
            return SearchTabPage::unavailable($more);
        }
        $hits = [];
        foreach ($resp['results'] as $r) {
            $hits[] = new SearchHit(
                title:      $r['title'] !== '' ? $r['title'] : $r['url'],
                url:        $r['href'],
                displayUrl: $r['url'],
                snippet:    $r['snippet'],
                meta:       $r['peer'] !== '' ? [$this->t->t('websearch.from_peer', ['peer' => $r['peer']])] : [],
                links:      WebSearchController::resultLinks($this->urlGen, $this->t, $slug, $r['url'], $r['host'], $member, $r['title']),
            );
        }
        $pages = max(1, intdiv($resp['total'] + max(1, $resp['page_size']) - 1, max(1, $resp['page_size'])));
        // Nothing found in an index that holds nothing: say so, so an empty
        // index isn't taken for a search with no match.
        $note = $hits === [] && $this->client->docCount() === 0 ? $this->t->t('websearch.index_empty') : '';
        return new SearchTabPage(true, $hits, $resp['total'], $resp['page'] < $pages, $more, $note);
    }

    public function status(): array
    {
        $this->t->load('WebSearch');
        $docs = $this->client->docCount();
        if ($docs === null) {
            return ['text' => $this->t->t('websearch.status.down'), 'problem' => true];
        }
        $crawl = $this->client->crawl();
        $text = $docs === 0
            ? $this->t->t('websearch.status.empty')
            : $this->t->t('websearch.status.docs', ['count' => number_format($docs)]);
        $last = $crawl['last'];
        if ($last !== null && $last['finished'] > 0) {
            $text .= ' ' . $this->t->t('websearch.status.crawled', ['date' => date('Y-m-d H:i', $last['finished'])]);
        }
        if ($crawl['old']) {
            // The likeliest reason for an index that never grows.
            $text .= ' ' . $this->t->t('websearch.status.old');
        }
        return ['text' => $text, 'problem' => $docs === 0 || $crawl['old']];
    }
}
