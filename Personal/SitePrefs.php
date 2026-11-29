<?php
declare(strict_types=1);

namespace AstrX\WebSearch\Personal;

use AstrX\WebSearch\WebSearchClient;
use PDO;

/**
 * A member's own rules for sites: boost, lower, block or pin a host in their
 * web results. One per host; at most {@see self::MAX} per account.
 */
final class SitePrefs
{
    public const int MAX = 200;
    public const array ACTIONS = ['boost', 'lower', 'block', 'pin'];

    public function __construct(private readonly PDO $pdo) {}

    /** @return list<array{host:string, action:string, created_at:string}> */
    public function list(string $userHex): array
    {
        if (!self::validId($userHex)) {
            return [];
        }
        try {
            $st = $this->pdo->prepare('SELECT host, action, created_at FROM websearch_site_pref
                                        WHERE user_id = UNHEX(:u) ORDER BY action, host');
            $st->execute([':u' => $userHex]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    $out[] = ['host' => self::s($row['host'] ?? ''), 'action' => self::s($row['action'] ?? ''),
                              'created_at' => self::s($row['created_at'] ?? '')];
                }
            }
            return $out;
        } catch (\PDOException) {
            return [];
        }
    }

    /**
     * Set the rule for one host. 'invalid' for a bad host or action, 'full'
     * past {@see self::MAX}, 'error' for a database failure, '' when done.
     */
    public function set(string $userHex, string $host, string $action): string
    {
        $host = WebSearchClient::host($host);
        if (!self::validId($userHex) || $host === '' || !in_array($action, self::ACTIONS, true)) {
            return 'invalid';
        }
        try {
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM websearch_site_pref WHERE user_id = UNHEX(:u) AND host <> :h');
            $st->execute([':u' => $userHex, ':h' => $host]);
            if ((int) $st->fetchColumn() >= self::MAX) {
                return 'full';
            }
            $this->pdo->prepare('INSERT INTO websearch_site_pref (user_id, host, action) VALUES (UNHEX(:u), :h, :a)
                                 ON DUPLICATE KEY UPDATE action = VALUES(action)')
                ->execute([':u' => $userHex, ':h' => $host, ':a' => $action]);
            return '';
        } catch (\PDOException) {
            return 'error';
        }
    }

    public function remove(string $userHex, string $host): bool
    {
        $host = WebSearchClient::host($host);
        if (!self::validId($userHex) || $host === '') {
            return false;
        }
        try {
            $st = $this->pdo->prepare('DELETE FROM websearch_site_pref WHERE user_id = UNHEX(:u) AND host = :h');
            $st->execute([':u' => $userHex, ':h' => $host]);
            return $st->rowCount() > 0;
        } catch (\PDOException) {
            return false;
        }
    }

    /** @return list<array{action:string, host:string}> the rules, for {@see LensRules::operators()} */
    public function rules(string $userHex): array
    {
        return array_map(static fn(array $p): array => ['action' => $p['action'], 'host' => $p['host']], $this->list($userHex));
    }

    public static function validId(string $hex): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $hex) === 1;
    }

    private static function s(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }
}
