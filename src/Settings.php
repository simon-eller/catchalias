<?php
declare(strict_types=1);

namespace Catchalias;

/** Behaviour settings, editable in the web interface (table settings). */
final class Settings
{
    public const DEFAULTS = [
        // Aliases
        'language' => '',                   // en | de ('' = app.locale from the config)
        'default_alias_format' => 'random_characters', // random_characters | random_words | uuid
        'default_alias_domain' => '',
        'catchall_enabled' => '1',          // create unknown addresses on first receipt
        'catchall_regex' => '',             // optional: only create matching addresses (like addy.io)
        'api_label' => 'Bitwarden',         // label for aliases created via API ('' = none)
        // Refusing
        'inactive_action' => 'bounce',      // discard | bounce
        'deleted_action' => 'bounce',       // discard | bounce
        'unknown_action' => 'bounce',       // discard | bounce
        'bounce_policy' => 'verified',      // verified | always
        'max_bounces_per_hour' => '30',
        // Forwarding
        'banner_position' => 'top',         // top | bottom | off
        'block_trackers' => '1',
        'spoof_warning' => '1',
        'spam_action' => 'forward',         // forward | tag | hold
        'hide_cc' => '1',                   // hide To/Cc so "reply all" leaks nothing
        'strip_read_receipts' => '1',
        'rewrite_unsubscribe' => '1',       // route mailto: unsubscribe links through the alias
        // Replies
        'replies_enabled' => '1',
        // Mailbox
        'keep_copies' => '1',
        'retention_days' => '30',
    ];

    private ?array $cache = null;

    public function __construct(private Database $db)
    {
    }

    private function load(): array
    {
        if ($this->cache === null) {
            $this->cache = [];
            foreach ($this->db->all('SELECT name, value FROM settings') as $row) {
                $this->cache[$row['name']] = (string)$row['value'];
            }
        }
        return $this->cache;
    }

    public function get(string $name): string
    {
        $all = $this->load();
        return $all[$name] ?? (self::DEFAULTS[$name] ?? '');
    }

    public function bool(string $name): bool
    {
        return $this->get($name) === '1';
    }

    public function int(string $name): int
    {
        return (int)$this->get($name);
    }

    public function set(string $name, string $value): void
    {
        try {
            $this->db->run('INSERT INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
        } catch (\PDOException $e) {
            if (!Database::isDuplicate($e)) {
                throw $e;
            }
            $this->db->run('UPDATE settings SET value = ? WHERE name = ?', [$value, $name]);
        }
        if ($this->cache !== null) {
            $this->cache[$name] = $value;
        }
    }

    public function json(string $name): array
    {
        $v = json_decode($this->get($name), true);
        return is_array($v) ? $v : [];
    }

    /** Stable ID of this installation (loop protection). */
    public function instanceId(): string
    {
        $id = $this->get('instance_id');
        if ($id === '') {
            $id = Util::token(8);
            $this->set('instance_id', $id);
        }
        return $id;
    }
}
