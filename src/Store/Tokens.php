<?php
declare(strict_types=1);

namespace Catchalias\Store;

use Catchalias\Database;
use Catchalias\Util;

/** API tokens (stored as SHA-256 only). */
final class Tokens
{
    public function __construct(private Database $db)
    {
    }

    public function all(): array
    {
        return $this->db->all('SELECT id, name, last_used_at, created_at FROM api_tokens ORDER BY id DESC');
    }

    /** @return string plain-text token (shown only once) */
    public function create(string $name): string
    {
        $plain = 'ca_' . Util::token(24);
        $this->db->insert('api_tokens', [
            'name' => Util::truncate(trim($name) ?: 'Token', 100),
            'token_hash' => hash('sha256', $plain),
            'created_at' => Util::now(),
        ]);
        return $plain;
    }

    public function verify(string $plain): ?array
    {
        $plain = trim($plain);
        if ($plain === '') {
            return null;
        }
        $row = $this->db->one('SELECT * FROM api_tokens WHERE token_hash = ?', [hash('sha256', $plain)]);
        if ($row) {
            $this->db->run('UPDATE api_tokens SET last_used_at = ? WHERE id = ?', [Util::now(), (int)$row['id']]);
        }
        return $row;
    }

    public function delete(int $id): void
    {
        $this->db->run('DELETE FROM api_tokens WHERE id = ?', [$id]);
    }
}
