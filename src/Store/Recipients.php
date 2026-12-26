<?php
declare(strict_types=1);

namespace Catchalias\Store;

use Catchalias\Database;
use Catchalias\Mail\Address;
use Catchalias\Util;

/** Real destination addresses mail is forwarded to. */
final class Recipients
{
    public function __construct(private Database $db)
    {
    }

    public function all(): array
    {
        return $this->db->all('SELECT r.*, (SELECT COUNT(*) FROM alias_recipient ar WHERE ar.recipient_id = r.id) AS alias_count'
            . ' FROM recipients r ORDER BY r.is_default DESC, r.email');
    }

    public function find(int $id): ?array
    {
        return $this->db->one('SELECT * FROM recipients WHERE id = ?', [$id]);
    }

    /** @param string[] $aliasDomains */
    public function add(string $email, string $label, array $aliasDomains, bool $default = false): int
    {
        $email = Address::normalize($email);
        if (!Address::isValid($email)) {
            throw new \InvalidArgumentException(t('Invalid email address.'));
        }
        if (in_array(Address::domain($email), array_map('strtolower', $aliasDomains), true)) {
            throw new \InvalidArgumentException(t('A recipient must not be on an alias domain (mail loop).'));
        }
        try {
            $id = $this->db->insert('recipients', [
                'email' => $email,
                'label' => $label !== '' ? Util::truncate($label, 190) : null,
                'is_default' => 0,
                'created_at' => Util::now(),
            ]);
        } catch (\PDOException $e) {
            if (Database::isDuplicate($e)) {
                throw new \InvalidArgumentException(t('This recipient already exists.'));
            }
            throw $e;
        }
        if ($default || (int)$this->db->value('SELECT COUNT(*) FROM recipients WHERE is_default = 1') === 0) {
            $this->setDefault($id);
        }
        return $id;
    }

    public function setDefault(int $id): void
    {
        $this->db->tx(function () use ($id): void {
            $this->db->run('UPDATE recipients SET is_default = 0');
            $this->db->run('UPDATE recipients SET is_default = 1 WHERE id = ?', [$id]);
        });
    }

    public function delete(int $id): void
    {
        $this->db->tx(function () use ($id): void {
            $this->db->run('DELETE FROM alias_recipient WHERE recipient_id = ?', [$id]);
            $this->db->run('DELETE FROM recipients WHERE id = ?', [$id]);
        });
        if ((int)$this->db->value('SELECT COUNT(*) FROM recipients WHERE is_default = 1') === 0) {
            $first = $this->db->value('SELECT id FROM recipients ORDER BY id LIMIT 1');
            if ($first !== null) {
                $this->setDefault((int)$first);
            }
        }
    }

    /** Destinations for an alias: assigned ones, otherwise the default. @return string[] */
    public function forAlias(int $aliasId): array
    {
        $rows = $this->db->all('SELECT r.email FROM recipients r JOIN alias_recipient ar ON ar.recipient_id = r.id WHERE ar.alias_id = ?', [$aliasId]);
        if ($rows === []) {
            $rows = $this->db->all('SELECT email FROM recipients WHERE is_default = 1');
        }
        return array_column($rows, 'email');
    }

    public function isRecipient(string $email): bool
    {
        return $this->db->value('SELECT id FROM recipients WHERE email = ?', [Address::normalize($email)]) !== null;
    }
}
