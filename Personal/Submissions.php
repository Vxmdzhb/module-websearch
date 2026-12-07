<?php
declare(strict_types=1);

namespace AstrX\WebSearch\Personal;

use PDO;

/**
 * Sites members suggest for the web index. An admin approves each one, which
 * sends it to the crawler's seed file through the engine (see
 * {@see \AstrX\WebSearch\WebSearchClient::seed()}), or rejects it.
 *
 * @phpstan-type Submission array{id:int, url:string, note:string, status:string, created_at:string,
 *                                user:string, reviewed_at:string}
 */
final class Submissions
{
    /** The most pending suggestions one member may have at a time. */
    public const int MAX_PENDING = 20;

    public function __construct(private readonly PDO $pdo) {}

    /** An http(s) address, or '' for anything else. */
    public static function cleanUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return '';
        }
        $p = parse_url($url);
        if (!is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)
            || ($p['host'] ?? '') === '' || isset($p['user']) || isset($p['pass'])) {
            return '';
        }
        return $url;
    }

    /** '' when added; 'invalid', 'onion', 'duplicate', 'full' or 'error' otherwise. */
    public function submit(string $userHex, string $url, string $note): string
    {
        $url = self::cleanUrl($url);
        if ($url === '' || !SitePrefs::validId($userHex)) {
            return 'invalid';
        }
        if (str_ends_with(strtolower((string) parse_url($url, PHP_URL_HOST)), '.onion')) {
            return 'onion';
        }
        $note = trim(mb_substr((string) preg_replace('/[\x00-\x09\x0b-\x1f\x7f]/', ' ', $note), 0, 500));
        try {
            $dup = $this->pdo->prepare("SELECT COUNT(*) FROM websearch_submission WHERE url = :u AND status <> 'rejected'");
            $dup->execute([':u' => $url]);
            if ((int) $dup->fetchColumn() > 0) {
                return 'duplicate';
            }
            $cnt = $this->pdo->prepare("SELECT COUNT(*) FROM websearch_submission WHERE user_id = UNHEX(:u) AND status = 'pending'");
            $cnt->execute([':u' => $userHex]);
            if ((int) $cnt->fetchColumn() >= self::MAX_PENDING) {
                return 'full';
            }
            $this->pdo->prepare('INSERT INTO websearch_submission (user_id, url, note) VALUES (UNHEX(:u), :url, :n)')
                ->execute([':u' => $userHex, ':url' => $url, ':n' => $note]);
            return '';
        } catch (\PDOException) {
            return 'error';
        }
    }

    /** @return list<Submission> a member's own, newest first */
    public function ofUser(string $userHex, int $limit = 50): array
    {
        if (!SitePrefs::validId($userHex)) {
            return [];
        }
        return $this->select('WHERE s.user_id = UNHEX(:u)', [':u' => $userHex], $limit);
    }

    /** @return list<Submission> waiting for review, oldest first */
    public function pending(int $limit = 100): array
    {
        return $this->select("WHERE s.status = 'pending'", [], $limit, 'ASC');
    }

    /** @return list<Submission> the latest decisions */
    public function reviewed(int $limit = 30): array
    {
        return $this->select("WHERE s.status <> 'pending'", [], $limit);
    }

    /** @return Submission|null */
    public function find(int $id): ?array
    {
        return $this->select('WHERE s.id = :id', [':id' => $id], 1)[0] ?? null;
    }

    /** Record a decision on a pending suggestion. False when it isn't pending. */
    public function decide(int $id, string $reviewerHex, bool $approve): bool
    {
        try {
            $st = $this->pdo->prepare("UPDATE websearch_submission
                                          SET status = :s, reviewed_by = UNHEX(:r), reviewed_at = CURRENT_TIMESTAMP
                                        WHERE id = :id AND status = 'pending'");
            $st->execute([':s' => $approve ? 'approved' : 'rejected',
                          ':r' => SitePrefs::validId($reviewerHex) ? $reviewerHex : null, ':id' => $id]);
            return $st->rowCount() === 1;
        } catch (\PDOException) {
            return false;
        }
    }

    /** Forget a decided suggestion (the list of decisions only; not the index). */
    public function forget(int $id): bool
    {
        try {
            $st = $this->pdo->prepare("DELETE FROM websearch_submission WHERE id = :id AND status <> 'pending'");
            $st->execute([':id' => $id]);
            return $st->rowCount() === 1;
        } catch (\PDOException) {
            return false;
        }
    }

    /**
     * @param array<string,string|int> $args
     * @return list<Submission>
     */
    private function select(string $where, array $args, int $limit, string $order = 'DESC'): array
    {
        try {
            $dir = $order === 'ASC' ? 'ASC' : 'DESC';
            $st = $this->pdo->prepare('SELECT s.id, s.url, s.note, s.status, s.created_at, COALESCE(u.username, \'\') AS user,
                                              COALESCE(s.reviewed_at, \'\') AS reviewed_at
                                         FROM websearch_submission s LEFT JOIN `user` u ON u.id = s.user_id '
                . $where . " ORDER BY s.created_at {$dir}, s.id {$dir} LIMIT " . max(1, min(500, $limit)));
            $st->execute($args);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $s = static fn(string $k): string => is_scalar($row[$k] ?? null) ? (string) $row[$k] : '';
                $out[] = ['id' => (int) $s('id'), 'url' => $s('url'), 'note' => $s('note'), 'status' => $s('status'),
                          'created_at' => $s('created_at'), 'user' => $s('user'), 'reviewed_at' => $s('reviewed_at')];
            }
            return $out;
        } catch (\PDOException) {
            return [];
        }
    }
}
