<?php
declare(strict_types=1);

namespace AstrX\WebSearch\Personal;

use AstrX\WebSearch\WebSearchClient;

/**
 * The rule language of lenses and site preferences: one rule per line,
 * an action and a host.
 *
 *     boost  docs.rs           its pages rank higher
 *     lower  pinterest.com     its pages rank lower
 *     block  example.com       its pages (and its subdomains') never show
 *     pin    wiki.archlinux.org  its matching pages come first
 *     only   lobste.rs         nothing but this site (one per lens)
 *     # a comment
 *
 * Each rule becomes an operator of the web engine's query language
 * (boost:, penalize:, -site:, pin:, site:), appended to the visitor's query.
 * Hosts are checked before use, so a rule can never add anything else to a
 * query.
 */
final class LensRules
{
    public const array ACTIONS = ['boost', 'lower', 'block', 'pin', 'only'];

    /** The most rules a lens holds. */
    public const int MAX_RULES = 200;

    /**
     * @return array{rules: list<array{action:string, host:string}>, bad: list<int>}
     *         the rules, and the numbers of the lines that are not "action host"
     */
    public static function parse(string $text): array
    {
        $rules = [];
        $bad   = [];
        $only  = 0;
        foreach (preg_split('/\R/u', $text) ?: [] as $i => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts  = preg_split('/\s+/', $line) ?: [];
            $action = strtolower($parts[0]);
            $host   = WebSearchClient::host($parts[1] ?? '');
            if (count($parts) !== 2 || !in_array($action, self::ACTIONS, true) || $host === ''
                || count($rules) >= self::MAX_RULES || ($action === 'only' && ++$only > 1)) {
                $bad[] = $i + 1;
                continue;
            }
            $rules[] = ['action' => $action, 'host' => $host];
        }
        return ['rules' => $rules, 'bad' => $bad];
    }

    /** @param list<array{action:string, host:string}> $rules */
    public static function format(array $rules): string
    {
        return implode("\n", array_map(static fn(array $r): string => $r['action'] . ' ' . $r['host'], $rules));
    }

    /**
     * The engine operators for $rules. A later rule for the same host
     * replaces an earlier one, so a member's own preference overrides a
     * lens's rule for that host.
     *
     * @param list<array{action:string, host:string}> $rules
     * @return list<string>
     */
    public static function operators(array $rules): array
    {
        $byHost = [];
        $only = '';
        foreach ($rules as $r) {
            if ($r['action'] === 'only') {
                $only = $r['host'];
                continue;
            }
            unset($byHost[$r['host']]);
            $byHost[$r['host']] = $r['action'];
        }
        $ops = $only !== '' ? ['site:' . $only] : [];
        foreach ($byHost as $host => $action) {
            $ops[] = match ($action) {
                'boost' => 'boost:' . $host,
                'lower' => 'penalize:' . $host,
                'block' => '-site:' . $host,
                default => 'pin:' . $host,
            };
        }
        return $ops;
    }
}
