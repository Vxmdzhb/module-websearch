<?php
declare(strict_types=1);

namespace AstrX\WebSearch\Personal;

use PDO;

/**
 * Lenses: named sets of {@see LensRules} that reshape web results.
 *
 * A lens without an owner is the site's, made by an admin and offered to
 * everyone; a member's own lenses are offered only to them. A visitor picks
 * one on the web search page (`lens=<id>`).
 *
 * @phpstan-type Lens array{id:int, owner:string, name:string, description:string, rules:string}
 */
final class Lenses
{
    /** The most lenses one member keeps. */
    public const int MAX_PER_MEMBER = 20;

    public function __construct(private readonly PDO $pdo) {}

    /**
     * The lenses $userHex may use: the site's, then their own ('' for a guest).
     *
     * @return list<Lens>
     */
    public function available(string $userHex): array
    {
        $own = SitePrefs::validId($userHex);
        return $this->select('WHERE owner_id IS NULL' . ($own ? ' OR owner_id = UNHEX(:u)' : ''),
            $own ? [':u' => $userHex] : []);
    }

    /** @return list<Lens> the site's lenses */
    public function site(): array
    {
        return $this->select('WHERE owner_id IS NULL', []);
    }

    /** @return list<Lens> */
    public function ownedBy(string $userHex): array
    {
        return SitePrefs::validId($userHex) ? $this->select('WHERE owner_id = UNHEX(:u)', [':u' => $userHex]) : [];
    }

    /** @return Lens|null one lens $userHex may use */
    public function usable(int $id, string $userHex): ?array
    {
        foreach ($this->available($userHex) as $lens) {
            if ($lens['id'] === $id) {
                return $lens;
            }
        }
        return null;
    }

    /**
     * Create (id 0) or update a lens of $ownerHex ('' for the site's). Returns
     * the bad rule lines, [] when saved, or [0] for anything else that failed
     * (no name, too many lenses, not theirs, the database).
     *
     * @return list<int>
     */
    public function save(int $id, string $ownerHex, string $name, string $description, string $rules): array
    {
        $name = trim(mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $name), 0, 64));
        $description = trim(mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $description), 0, 255));
        $parsed = LensRules::parse($rules);
        if ($parsed['bad'] !== []) {
            return $parsed['bad'];
        }
        if ($name === '' || ($ownerHex !== '' && !SitePrefs::validId($ownerHex))) {
            return [0];
        }
        $text = LensRules::format($parsed['rules']);
        $owner = $ownerHex === '' ? 'owner_id IS NULL' : 'owner_id = UNHEX(:o)';
        $ownerArg = $ownerHex === '' ? [] : [':o' => $ownerHex];
        try {
            if ($id > 0) {
                $st = $this->pdo->prepare("UPDATE websearch_lens SET name = :n, description = :d, rules = :r
                                            WHERE id = :id AND {$owner}");
                $st->execute([':n' => $name, ':d' => $description, ':r' => $text, ':id' => $id] + $ownerArg);
                // rowCount is 0 for an unchanged row too: check it is theirs.
                $chk = $this->pdo->prepare("SELECT COUNT(*) FROM websearch_lens WHERE id = :id AND {$owner}");
                $chk->execute([':id' => $id] + $ownerArg);
                return (int) $chk->fetchColumn() === 1 ? [] : [0];
            }
            if ($ownerHex !== '') {
                $cnt = $this->pdo->prepare('SELECT COUNT(*) FROM websearch_lens WHERE owner_id = UNHEX(:o)');
                $cnt->execute($ownerArg);
                if ((int) $cnt->fetchColumn() >= self::MAX_PER_MEMBER) {
                    return [0];
                }
            }
            $this->pdo->prepare('INSERT INTO websearch_lens (owner_id, name, description, rules)
                                 VALUES (' . ($ownerHex === '' ? 'NULL' : 'UNHEX(:o)') . ', :n, :d, :r)')
                ->execute([':n' => $name, ':d' => $description, ':r' => $text] + $ownerArg);
            return [];
        } catch (\PDOException) {
            return [0];
        }
    }

    public function delete(int $id, string $ownerHex): bool
    {
        if ($ownerHex !== '' && !SitePrefs::validId($ownerHex)) {
            return false;
        }
        try {
            $st = $this->pdo->prepare('DELETE FROM websearch_lens WHERE id = :id AND '
                . ($ownerHex === '' ? 'owner_id IS NULL' : 'owner_id = UNHEX(:o)'));
            $st->execute([':id' => $id] + ($ownerHex === '' ? [] : [':o' => $ownerHex]));
            return $st->rowCount() > 0;
        } catch (\PDOException) {
            return false;
        }
    }

    /**
     * @param array<string,string> $args
     * @return list<Lens>
     */
    private function select(string $where, array $args): array
    {
        try {
            $st = $this->pdo->prepare('SELECT id, LOWER(HEX(owner_id)) AS owner, name, description, rules
                                         FROM websearch_lens ' . $where . ' ORDER BY owner_id IS NOT NULL, name, id');
            $st->execute($args);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $out[] = [
                    'id'          => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
                    'owner'       => is_string($row['owner'] ?? null) ? $row['owner'] : '',
                    'name'        => is_string($row['name'] ?? null) ? $row['name'] : '',
                    'description' => is_string($row['description'] ?? null) ? $row['description'] : '',
                    'rules'       => is_string($row['rules'] ?? null) ? $row['rules'] : '',
                ];
            }
            return $out;
        } catch (\PDOException) {
            return [];
        }
    }
}
