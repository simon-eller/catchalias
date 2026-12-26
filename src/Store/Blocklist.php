<?php
declare(strict_types=1);

namespace Catchalias\Store;

use Catchalias\Database;
use Catchalias\Mail\Address;
use Catchalias\Util;

/** Blocked senders: exact address or whole domain (including subdomains). */
final class Blocklist
{
    public function __construct(private Database $db)
    {
    }

    public function all(): array
    {
        return $this->db->all('SELECT * FROM blocklist ORDER BY type, value');
    }

    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM blocklist WHERE id = ?', [$id]);
    }

    public function findByValue(string $value): ?array
    {
        return $this->db->one('SELECT * FROM blocklist WHERE value = ?', [strtolower(trim($value))]);
    }

    /** Accepts "a@b.de", "@b.de", "*@b.de" or "b.de". */
    public function add(string $entry, string $comment = ''): int
    {
        $entry = strtolower(trim($entry));
        $entry = preg_replace('/^\*?@/', '', $entry) ?? $entry;
        if (str_contains($entry, '@')) {
            if (!Address::isValid($entry)) {
                throw new \InvalidArgumentException(t('Invalid email address.'));
            }
            $type = 'email';
        } else {
            $entry = ltrim($entry, '.');
            if (!preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $entry)) {
                throw new \InvalidArgumentException(t('Invalid domain.'));
            }
            $type = 'domain';
        }
        try {
            return $this->db->insert('blocklist', [
                'type' => $type,
                'value' => $entry,
                'comment' => $comment !== '' ? Util::truncate($comment, 255) : null,
                'created_at' => Util::now(),
            ]);
        } catch (\PDOException $e) {
            if (Database::isDuplicate($e)) {
                throw new \InvalidArgumentException(t('This entry is already blocked.'));
            }
            throw $e;
        }
    }

    public function delete(int $id): void
    {
        $this->db->run('DELETE FROM blocklist WHERE id = ?', [$id]);
    }

    /** Returns the matching entry for one of the addresses, or null. @param string[] $emails */
    public function match(array $emails): ?array
    {
        $candidates = [];
        foreach ($emails as $email) {
            $email = Address::normalize($email);
            if ($email === '') {
                continue;
            }
            $candidates[] = $email;
            $labels = explode('.', Address::domain($email));
            for ($i = 0; $i < count($labels) - 1; $i++) {
                $candidates[] = implode('.', array_slice($labels, $i));
            }
        }
        $candidates = array_values(array_unique($candidates));
        if ($candidates === []) {
            return null;
        }
        $row = $this->db->one('SELECT * FROM blocklist WHERE value IN (' . Database::placeholders(count($candidates)) . ')'
            . " ORDER BY CASE WHEN type = 'email' THEN 0 ELSE 1 END LIMIT 1", $candidates);
        if ($row) {
            $this->db->run('UPDATE blocklist SET hits = hits + 1, last_hit_at = ? WHERE id = ?', [Util::now(), (int)$row['id']]);
        }
        return $row;
    }
}
