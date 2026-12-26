<?php
declare(strict_types=1);

namespace Catchalias\Store;

use Catchalias\Database;
use Catchalias\Util;

/** Activity log. */
final class Events
{
    /** English source strings – translate with t() when displaying. */
    public const LABELS = [
        'forwarded' => 'Forwarded',
        'blocked' => 'Blocked (blocklist)',
        'discarded' => 'Discarded',
        'bounced' => 'Refused (bounce sent)',
        'rejected' => 'Refused (no bounce)',
        'replied' => 'Reply sent',
        'sent' => 'Sent via alias',
        'created' => 'Alias created',
        'spam' => 'Spam held back',
        'failed' => 'Delivery failed',
        'dsn' => 'Bounce received',
        'error' => 'Error',
        'warning' => 'Warning',
        'reply_denied' => 'Reply refused',
    ];

    public static function label(string $type): string
    {
        return isset(self::LABELS[$type]) ? t(self::LABELS[$type]) : $type;
    }

    public function __construct(private Database $db)
    {
    }

    public function log(string $type, ?int $aliasId, ?string $sender = null, ?string $recipient = null, ?string $subject = null, ?string $detail = null): void
    {
        $this->db->insert('events', [
            'alias_id' => $aliasId,
            'type' => $type,
            'sender' => $sender !== null ? Util::truncate($sender, 255) : null,
            'recipient' => $recipient !== null ? Util::truncate($recipient, 255) : null,
            'subject' => $subject !== null ? Util::truncate($subject, 255) : null,
            'detail' => $detail !== null ? Util::truncate($detail, 4000) : null,
            'created_at' => Util::now(),
        ]);
    }

    /** @return array{rows:array,total:int} */
    public function search(array $f, int $page = 1, int $perPage = 100): array
    {
        $where = [];
        $p = [];
        if (!empty($f['type']) && isset(self::LABELS[$f['type']])) {
            $where[] = 'e.type = ?';
            $p[] = $f['type'];
        }
        if (!empty($f['alias'])) {
            $where[] = 'e.alias_id = ?';
            $p[] = (int)$f['alias'];
        }
        if (($f['q'] ?? '') !== '') {
            $where[] = "(e.sender LIKE ? ESCAPE '!' OR e.recipient LIKE ? ESCAPE '!' OR e.subject LIKE ? ESCAPE '!')";
            array_push($p, Database::like($f['q']), Database::like($f['q']), Database::like($f['q']));
        }
        $sql = ' FROM events e LEFT JOIN aliases a ON a.id = e.alias_id' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $total = (int)$this->db->value('SELECT COUNT(*)' . $sql, $p);
        $rows = $this->db->all('SELECT e.*, a.email AS alias_email' . $sql . ' ORDER BY e.id DESC LIMIT ? OFFSET ?',
            [...$p, $perPage, max(0, ($page - 1) * $perPage)]);
        return ['rows' => $rows, 'total' => $total];
    }

    public function find(int $id): ?array
    {
        return $this->db->one('SELECT e.*, a.email AS alias_email, a.description AS alias_description FROM events e'
            . ' LEFT JOIN aliases a ON a.id = e.alias_id WHERE e.id = ?', [$id]);
    }

    public function delete(int $id): void
    {
        $this->db->run('DELETE FROM events WHERE id = ?', [$id]);
    }

    public function recent(int $limit = 10, ?int $aliasId = null): array
    {
        if ($aliasId !== null) {
            return $this->db->all('SELECT e.*, a.email AS alias_email FROM events e LEFT JOIN aliases a ON a.id = e.alias_id'
                . ' WHERE e.alias_id = ? ORDER BY e.id DESC LIMIT ?', [$aliasId, $limit]);
        }
        return $this->db->all('SELECT e.*, a.email AS alias_email FROM events e LEFT JOIN aliases a ON a.id = e.alias_id ORDER BY e.id DESC LIMIT ?', [$limit]);
    }

    public function countSince(string $type, int $since, ?string $recipient = null, ?string $sender = null): int
    {
        $sql = 'SELECT COUNT(*) FROM events WHERE type = ? AND created_at >= ?';
        $p = [$type, $since];
        if ($recipient !== null) {
            $sql .= ' AND recipient = ?';
            $p[] = $recipient;
        }
        if ($sender !== null) {
            $sql .= ' AND sender = ?';
            $p[] = $sender;
        }
        return (int)$this->db->value($sql, $p);
    }

    /** Daily totals of the last N days for a chart. @return array<string,array<string,int>> */
    public function daily(int $days = 14): array
    {
        $since = strtotime('today') - ($days - 1) * 86400;
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $out[date('Y-m-d', $since + $i * 86400)] = ['forwarded' => 0, 'blocked' => 0, 'replied' => 0];
        }
        $rows = $this->db->all("SELECT type, created_at FROM events WHERE created_at >= ? AND type IN ('forwarded','blocked','discarded','bounced','rejected','replied','sent','spam')", [$since]);
        foreach ($rows as $r) {
            $d = date('Y-m-d', (int)$r['created_at']);
            if (!isset($out[$d])) {
                continue;
            }
            $k = match ($r['type']) {
                'forwarded' => 'forwarded',
                'replied', 'sent' => 'replied',
                default => 'blocked',
            };
            $out[$d][$k]++;
        }
        return $out;
    }

    public function prune(int $olderThanDays): int
    {
        return $this->db->run('DELETE FROM events WHERE created_at < ?', [Util::now() - $olderThanDays * 86400])->rowCount();
    }
}
