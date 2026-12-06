<?php
declare(strict_types=1);

namespace AstrX\WebSearch;

use AstrX\I18n\Translator;
use AstrX\Search\Tab\SearchHit;
use AstrX\Search\Tab\SearchTab;
use AstrX\Search\Tab\SearchTabPage;
use AstrX\Search\Tab\SearchTabStatus;

/**
 * The Search page's "Other engines" tab: what Google, Bing, DuckDuckGo,
 * Wikipedia and SearXNG's other engines answer, merged by a SearXNG on
 * loopback ({@see MetaSearchClient}). Each result says which engines found
 * it. With nothing found, the tab says which engines didn't answer, and why.
 * Admin → Search switches it off like any tab (key 'meta').
 */
final class MetaSearchTab implements SearchTab, SearchTabStatus
{
    /** SearXNG gives about ten results a page. */
    private const int PAGE = 10;

    public function __construct(
        private readonly MetaSearchClient $client,
        private readonly MetaSearchConfig $config,
        private readonly Translator $t,
    ) {}

    public function key(): string
    {
        return 'meta';
    }

    public function label(): string
    {
        $this->t->load('WebSearch');
        return $this->t->t('metasearch.tab');
    }

    public function order(): int
    {
        return 15;
    }

    public function search(string $query, int $page): SearchTabPage
    {
        $this->t->load('WebSearch');
        $resp = $this->client->search($query, $page);
        if (!$resp['ok']) {
            return SearchTabPage::unavailable();
        }
        $hits = [];
        foreach ($resp['results'] as $r) {
            $meta = [];
            if ($r['engines'] !== []) {
                $meta[] = $this->t->t('metasearch.found_by', ['engines' => implode(', ', $r['engines'])]);
            }
            if ($r['date'] !== '') {
                $meta[] = $r['date'];
            }
            $hits[] = new SearchHit(
                title:      $r['title'] !== '' ? $r['title'] : $r['url'],
                url:        $r['href'],
                displayUrl: $r['url'],
                snippet:    $r['snippet'],
                meta:       $meta,
            );
        }
        $note = '';
        if ($hits === []) {
            $silent = array_map(
                static fn(array $u): string => $u['reason'] !== '' ? $u['engine'] . ' (' . $u['reason'] . ')' : $u['engine'],
                $resp['unresponsive'],
            );
            $note = $silent !== []
                ? $this->t->t('metasearch.silent', ['engines' => implode(', ', $silent)])
                : ($resp['suggestions'] !== [] ? $this->t->t('metasearch.suggest', ['q' => implode(' · ', $resp['suggestions'])]) : '');
        }
        $total = ($page - 1) * self::PAGE + count($hits);
        return new SearchTabPage(true, $hits, $total, count($hits) >= self::PAGE && $page < 10, '', $note);
    }

    public function status(): array
    {
        $this->t->load('WebSearch');
        return $this->client->healthy()
            ? ['text' => $this->t->t('metasearch.status.up', ['at' => $this->config->baseUrl()]), 'problem' => false]
            : ['text' => $this->t->t('metasearch.status.down', ['at' => $this->config->baseUrl()]), 'problem' => true];
    }
}
