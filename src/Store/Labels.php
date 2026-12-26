<?php
declare(strict_types=1);

namespace Catchalias\Store;

use Catchalias\Database;
use Catchalias\Util;

final class Labels
{
    /** Same palette as addy.io (plus the same order of the original Catchalias colours). */
    public const COLORS = ['#64748b', '#ef4444', '#f97316', '#eab308', '#22c55e', '#14b8a6', '#3b82f6', '#8b5cf6', '#ec4899', '#06b6d4'];

    public function __construct(private Database $db)
    {
    }

    public function all(): array
    {
        return $this->db->all('SELECT l.*, (SELECT COUNT(*) FROM alias_label al WHERE al.label_id = l.id) AS alias_count'
            . ' FROM labels l ORDER BY l.name');
    }

    public function find(int $id): ?array
    {
        return $this->db->one('SELECT l.*, (SELECT COUNT(*) FROM alias_label al WHERE al.label_id = l.id) AS alias_count FROM labels l WHERE l.id = ?', [$id]);
    }

    public function findByName(string $name): ?array
    {
        return $this->db->one('SELECT * FROM labels WHERE name = ?', [trim($name)]);
    }

    public function create(string $name, string $color = ''): int
    {
        $name = Util::truncate(trim($name), 100);
        if ($name === '') {
            throw new \InvalidArgumentException(t('Name is missing.'));
        }
        return $this->db->insert('labels', ['name' => $name, 'color' => self::color($color), 'created_at' => Util::now()]);
    }

    /** Gets or creates a label. */
    public function ensure(string $name): int
    {
        $l = $this->findByName($name);
        return $l ? (int)$l['id'] : $this->create($name, self::COLORS[6]);
    }

    public function update(int $id, string $name, string $color): void
    {
        $this->db->update('labels', ['name' => Util::truncate(trim($name), 100), 'color' => self::color($color)], 'id = ?', [$id]);
    }

    public function delete(int $id): void
    {
        $this->db->tx(function () use ($id): void {
            $this->db->run('DELETE FROM alias_label WHERE label_id = ?', [$id]);
            $this->db->run('DELETE FROM labels WHERE id = ?', [$id]);
        });
    }

    public static function color(string $c): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? strtolower($c) : self::COLORS[0];
    }
}
