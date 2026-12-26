<?php
declare(strict_types=1);

namespace Catchalias\Store;

use Catchalias\Database;
use Catchalias\Util;

/** Senders per alias with a secret reply token (alias+TOKEN@domain). */
final class Contacts
{
    public function __construct(private Database $db)
    {
    }

    public function forAlias(int $aliasId, int $limit = 100): array
    {
        return $this->db->all('SELECT * FROM contacts WHERE alias_id = ? ORDER BY COALESCE(last_received_at, created_at) DESC LIMIT ?', [$aliasId, $limit]);
    }

    public function findByToken(string $token): ?array
    {
        return $this->db->one('SELECT * FROM contacts WHERE token = ?', [strtolower($token)]);
    }

    /** Gets or creates a contact. */
    public function ensure(int $aliasId, string $email, string $name = ''): array
    {
        $email = strtolower($email);
        $row = $this->db->one('SELECT * FROM contacts WHERE alias_id = ? AND email = ?', [$aliasId, $email]);
        if ($row) {
            if ($name !== '' && $name !== (string)$row['name']) {
                $this->db->run('UPDATE contacts SET name = ? WHERE id = ?', [Util::truncate($name, 190), (int)$row['id']]);
                $row['name'] = $name;
            }
            return $row;
        }
        for ($i = 0; $i < 5; $i++) {
            try {
                $id = $this->db->insert('contacts', [
                    'alias_id' => $aliasId,
                    'email' => $email,
                    'name' => $name !== '' ? Util::truncate($name, 190) : null,
                    'token' => Util::randomString(20),
                    'created_at' => Util::now(),
                ]);
                return $this->db->one('SELECT * FROM contacts WHERE id = ?', [$id]) ?? [];
            } catch (\PDOException $e) {
                if (!Database::isDuplicate($e)) {
                    throw $e;
                }
                $row = $this->db->one('SELECT * FROM contacts WHERE alias_id = ? AND email = ?', [$aliasId, $email]);
                if ($row) {
                    return $row;
                }
            }
        }
        throw new \RuntimeException(t('Contact could not be created.'));
    }

    public function touch(int $id, string $what): void
    {
        $col = $what === 'replied' ? 'replied' : 'received';
        $this->db->run("UPDATE contacts SET emails_$col = emails_$col + 1, last_{$col}_at = ? WHERE id = ?", [Util::now(), $id]);
    }
}
