<?php
declare(strict_types=1);

namespace Catchalias\Store;

use Catchalias\Database;
use Catchalias\Util;

final class Aliases
{
    public const STATUSES = ['active', 'inactive', 'deleted'];
    private const COUNTERS = ['forwarded', 'blocked', 'replied', 'sent'];

    public function __construct(private Database $db)
    {
    }

    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM aliases WHERE id = ?', [$id]);
    }

    public function findByEmail(string $email): ?array
    {
        return $this->db->one('SELECT * FROM aliases WHERE email = ?', [strtolower($email)]);
    }

    public function create(string $local, string $domain, array $extra = []): array
    {
        $local = strtolower($local);
        $domain = strtolower($domain);
        $now = Util::now();
        $id = $this->db->insert('aliases', [
            'email' => $local . '@' . $domain,
            'local_part' => $local,
            'domain' => $domain,
            'description' => $extra['description'] ?? null,
            'from_name' => $extra['from_name'] ?? null,
            'status' => $extra['status'] ?? 'active',
            'created_via' => $extra['created_via'] ?? 'manual',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return $this->find($id) ?? throw new \RuntimeException(t('Alias could not be created.'));
    }

    public function update(int $id, array $data): void
    {
        $allowed = array_intersect_key($data, array_flip(['description', 'from_name', 'pinned']));
        if ($allowed === []) {
            return;
        }
        $allowed['updated_at'] = Util::now();
        $this->db->update('aliases', $allowed, 'id = ?', [$id]);
    }

    public function setStatus(int $id, string $status): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException(t('Invalid status'));
        }
        $this->db->update('aliases', [
            'status' => $status,
            'updated_at' => Util::now(),
            'deleted_at' => $status === 'deleted' ? Util::now() : null,
        ], 'id = ?', [$id]);
    }

    /** Remove permanently ("forget"). */
    public function forget(int $id): void
    {
        $this->db->tx(function () use ($id): void {
            $this->db->run('DELETE FROM alias_label WHERE alias_id = ?', [$id]);
            $this->db->run('DELETE FROM alias_recipient WHERE alias_id = ?', [$id]);
            $this->db->run('DELETE FROM contacts WHERE alias_id = ?', [$id]);
            $this->db->run('UPDATE events SET alias_id = NULL WHERE alias_id = ?', [$id]);
            $this->db->run('DELETE FROM aliases WHERE id = ?', [$id]);
        });
    }

    public function count(string $counter, int $id, int $trackers = 0): void
    {
        if (!in_array($counter, self::COUNTERS, true)) {
            return;
        }
        $now = Util::now();
        $sql = "UPDATE aliases SET emails_$counter = emails_$counter + 1, last_{$counter}_at = ?, last_received_at = "
            . ($counter === 'forwarded' || $counter === 'blocked' ? '?' : 'last_received_at')
            . ', trackers_blocked = trackers_blocked + ? WHERE id = ?';
        $params = $counter === 'forwarded' || $counter === 'blocked' ? [$now, $now, $trackers, $id] : [$now, $trackers, $id];
        $this->db->run($sql, $params);
    }

    /**
     * @param array{q?:string,status?:string|string[],label?:int,domain?:string,via?:string,sort?:string,order?:string,
     *               pinned?:bool|null,ids?:int[],recipient?:int|null,recipient_is_default?:bool} $f
     * @return array{rows:array,total:int}
     */
    public function search(array $f, int $page = 1, int $perPage = 50): array
    {
        $where = [];
        $p = [];
        $status = $f['status'] ?? '';
        if (in_array($status, self::STATUSES, true)) {
            $where[] = 'a.status = ?';
            $p[] = $status;
        } elseif (is_array($status)) {
            $status = array_values(array_intersect($status, self::STATUSES));
            $where[] = $status === [] ? '1 = 0' : 'a.status IN (' . Database::placeholders(count($status)) . ')';
            array_push($p, ...$status);
        } elseif ($status !== 'all') {
            $where[] = "a.status <> 'deleted'";
        }
        if (($f['q'] ?? '') !== '') {
            $where[] = "(a.email LIKE ? ESCAPE '!' OR a.description LIKE ? ESCAPE '!')";
            $p[] = Database::like($f['q']);
            $p[] = Database::like($f['q']);
        }
        if (($f['pinned'] ?? null) !== null) {
            $where[] = 'a.pinned = ?';
            $p[] = $f['pinned'] ? 1 : 0;
        }
        if (!empty($f['ids'])) {
            $where[] = 'a.id IN (' . Database::placeholders(count($f['ids'])) . ')';
            array_push($p, ...array_map('intval', $f['ids']));
        }
        if (($f['recipient'] ?? null) !== null) {
            // aliases using this recipient; for the default recipient also those without own recipients
            $where[] = '(EXISTS (SELECT 1 FROM alias_recipient ar WHERE ar.alias_id = a.id AND ar.recipient_id = ?)'
                . (!empty($f['recipient_is_default']) ? ' OR NOT EXISTS (SELECT 1 FROM alias_recipient ar2 WHERE ar2.alias_id = a.id)' : '') . ')';
            $p[] = (int)$f['recipient'];
        }
        if (!empty($f['label'])) {
            $where[] = 'EXISTS (SELECT 1 FROM alias_label al WHERE al.alias_id = a.id AND al.label_id = ?)';
            $p[] = (int)$f['label'];
        }
        if (($f['domain'] ?? '') !== '') {
            $where[] = 'a.domain = ?';
            $p[] = $f['domain'];
        }
        if (($f['via'] ?? '') !== '') {
            $where[] = 'a.created_via = ?';
            $p[] = $f['via'];
        }
        $sql = ' FROM aliases a' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $order = $f['order'] ?? match ($f['sort'] ?? '') {
            'oldest' => 'a.created_at ASC, a.id ASC',
            'email' => 'a.email ASC',
            'activity' => 'COALESCE(a.last_received_at, 0) DESC, a.id DESC',
            'forwarded' => 'a.emails_forwarded DESC, a.id DESC',
            'blocked' => 'a.emails_blocked DESC, a.id DESC',
            default => 'a.created_at DESC, a.id DESC',
        };
        $total = (int)$this->db->value('SELECT COUNT(*)' . $sql, $p);
        $rows = $this->db->all('SELECT a.*' . $sql . ' ORDER BY ' . $order . ' LIMIT ? OFFSET ?',
            [...$p, $perPage, max(0, ($page - 1) * $perPage)]);
        return ['rows' => $this->withLabels($rows), 'total' => $total];
    }

    /** Attaches labels to rows (key 'labels'). */
    public function withLabels(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $labels = $this->db->all('SELECT al.alias_id, l.id, l.name, l.color FROM alias_label al JOIN labels l ON l.id = al.label_id'
            . ' WHERE al.alias_id IN (' . Database::placeholders(count($ids)) . ') ORDER BY l.name', $ids);
        $by = [];
        foreach ($labels as $l) {
            $by[(int)$l['alias_id']][] = $l;
        }
        foreach ($rows as &$r) {
            $r['labels'] = $by[(int)$r['id']] ?? [];
        }
        return $rows;
    }

    /** @return int[] */
    public function labelIds(int $aliasId): array
    {
        return array_map('intval', array_column($this->db->all('SELECT label_id FROM alias_label WHERE alias_id = ?', [$aliasId]), 'label_id'));
    }

    /** @param int[] $labelIds */
    public function setLabels(int $aliasId, array $labelIds): void
    {
        $this->db->tx(function () use ($aliasId, $labelIds): void {
            $this->db->run('DELETE FROM alias_label WHERE alias_id = ?', [$aliasId]);
            foreach (array_unique(array_map('intval', $labelIds)) as $lid) {
                if ($lid > 0) {
                    $this->db->insert('alias_label', ['alias_id' => $aliasId, 'label_id' => $lid]);
                }
            }
        });
    }

    public function addLabel(int $aliasId, int $labelId): void
    {
        if (!in_array($labelId, $this->labelIds($aliasId), true)) {
            $this->db->insert('alias_label', ['alias_id' => $aliasId, 'label_id' => $labelId]);
        }
    }

    public function removeLabel(int $aliasId, int $labelId): void
    {
        $this->db->run('DELETE FROM alias_label WHERE alias_id = ? AND label_id = ?', [$aliasId, $labelId]);
    }

    /** @return int[] */
    public function recipientIds(int $aliasId): array
    {
        return array_map('intval', array_column($this->db->all('SELECT recipient_id FROM alias_recipient WHERE alias_id = ?', [$aliasId]), 'recipient_id'));
    }

    /** @param int[] $ids */
    public function setRecipients(int $aliasId, array $ids): void
    {
        $this->db->tx(function () use ($aliasId, $ids): void {
            $this->db->run('DELETE FROM alias_recipient WHERE alias_id = ?', [$aliasId]);
            foreach (array_unique(array_map('intval', $ids)) as $rid) {
                if ($rid > 0) {
                    $this->db->insert('alias_recipient', ['alias_id' => $aliasId, 'recipient_id' => $rid]);
                }
            }
        });
    }

    /** @return array<string,int> */
    public function stats(): array
    {
        $out = ['active' => 0, 'inactive' => 0, 'deleted' => 0];
        foreach ($this->db->all('SELECT status, COUNT(*) AS n FROM aliases GROUP BY status') as $r) {
            $out[$r['status']] = (int)$r['n'];
        }
        $sums = $this->db->one('SELECT COALESCE(SUM(emails_forwarded),0) AS forwarded, COALESCE(SUM(emails_blocked),0) AS blocked,'
            . ' COALESCE(SUM(emails_replied),0) AS replied, COALESCE(SUM(emails_sent),0) AS sent,'
            . ' COALESCE(SUM(trackers_blocked),0) AS trackers FROM aliases') ?? [];
        foreach ($sums as $k => $v) {
            $out[$k] = (int)$v;
        }
        return $out;
    }

    /** @return string[] */
    public function domainsInUse(): array
    {
        return array_column($this->db->all('SELECT DISTINCT domain FROM aliases ORDER BY domain'), 'domain');
    }
}
