<?php
declare(strict_types=1);

namespace Catchalias;

/** Schema migrations, portable across MySQL/MariaDB and SQLite. */
final class Migrations
{
    /** @return array<int, string[]> */
    private static function all(): array
    {
        return [
            1 => [
                'CREATE TABLE settings (name VARCHAR(100) NOT NULL PRIMARY KEY, value TEXT NULL){ENGINE}',
                'CREATE TABLE users (
                    id {AI},
                    username VARCHAR(100) NOT NULL UNIQUE,
                    password_hash VARCHAR(255) NOT NULL,
                    totp_secret VARCHAR(64) NULL,
                    created_at BIGINT NOT NULL
                ){ENGINE}',
                'CREATE TABLE aliases (
                    id {AI},
                    email VARCHAR(255) NOT NULL UNIQUE,
                    local_part VARCHAR(190) NOT NULL,
                    domain VARCHAR(190) NOT NULL,
                    description TEXT NULL,
                    from_name VARCHAR(190) NULL,
                    status VARCHAR(10) NOT NULL DEFAULT \'active\',
                    created_via VARCHAR(20) NOT NULL DEFAULT \'manual\',
                    emails_forwarded INTEGER NOT NULL DEFAULT 0,
                    emails_blocked INTEGER NOT NULL DEFAULT 0,
                    emails_replied INTEGER NOT NULL DEFAULT 0,
                    emails_sent INTEGER NOT NULL DEFAULT 0,
                    trackers_blocked INTEGER NOT NULL DEFAULT 0,
                    last_received_at BIGINT NULL,
                    last_forwarded_at BIGINT NULL,
                    last_blocked_at BIGINT NULL,
                    last_replied_at BIGINT NULL,
                    last_sent_at BIGINT NULL,
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL,
                    deleted_at BIGINT NULL
                ){ENGINE}',
                'CREATE INDEX aliases_status ON aliases (status)',
                'CREATE INDEX aliases_domain ON aliases (domain)',
                'CREATE TABLE recipients (
                    id {AI},
                    email VARCHAR(255) NOT NULL UNIQUE,
                    label VARCHAR(190) NULL,
                    is_default INTEGER NOT NULL DEFAULT 0,
                    created_at BIGINT NOT NULL
                ){ENGINE}',
                'CREATE TABLE alias_recipient (
                    alias_id INTEGER NOT NULL,
                    recipient_id INTEGER NOT NULL,
                    PRIMARY KEY (alias_id, recipient_id)
                ){ENGINE}',
                'CREATE TABLE labels (
                    id {AI},
                    name VARCHAR(100) NOT NULL UNIQUE,
                    color VARCHAR(7) NOT NULL DEFAULT \'#64748b\',
                    created_at BIGINT NOT NULL
                ){ENGINE}',
                'CREATE TABLE alias_label (
                    alias_id INTEGER NOT NULL,
                    label_id INTEGER NOT NULL,
                    PRIMARY KEY (alias_id, label_id)
                ){ENGINE}',
                'CREATE INDEX alias_label_label ON alias_label (label_id)',
                'CREATE TABLE blocklist (
                    id {AI},
                    type VARCHAR(10) NOT NULL,
                    value VARCHAR(255) NOT NULL UNIQUE,
                    comment VARCHAR(255) NULL,
                    hits INTEGER NOT NULL DEFAULT 0,
                    last_hit_at BIGINT NULL,
                    created_at BIGINT NOT NULL
                ){ENGINE}',
                'CREATE TABLE contacts (
                    id {AI},
                    alias_id INTEGER NOT NULL,
                    email VARCHAR(255) NOT NULL,
                    name VARCHAR(190) NULL,
                    token VARCHAR(32) NOT NULL UNIQUE,
                    emails_received INTEGER NOT NULL DEFAULT 0,
                    emails_replied INTEGER NOT NULL DEFAULT 0,
                    last_received_at BIGINT NULL,
                    last_replied_at BIGINT NULL,
                    created_at BIGINT NOT NULL
                ){ENGINE}',
                'CREATE UNIQUE INDEX contacts_alias_email ON contacts (alias_id, email)',
                'CREATE TABLE api_tokens (
                    id {AI},
                    name VARCHAR(100) NOT NULL,
                    token_hash VARCHAR(64) NOT NULL UNIQUE,
                    last_used_at BIGINT NULL,
                    created_at BIGINT NOT NULL
                ){ENGINE}',
                'CREATE TABLE events (
                    id {AI},
                    alias_id INTEGER NULL,
                    type VARCHAR(20) NOT NULL,
                    sender VARCHAR(255) NULL,
                    recipient VARCHAR(255) NULL,
                    subject VARCHAR(255) NULL,
                    detail TEXT NULL,
                    created_at BIGINT NOT NULL
                ){ENGINE}',
                'CREATE INDEX events_alias ON events (alias_id)',
                'CREATE INDEX events_created ON events (created_at)',
                'CREATE INDEX events_type ON events (type)',
                'CREATE TABLE message_state (
                    msg_key VARCHAR(64) NOT NULL PRIMARY KEY,
                    attempts INTEGER NOT NULL DEFAULT 0,
                    done INTEGER NOT NULL DEFAULT 0,
                    result VARCHAR(20) NULL,
                    created_at BIGINT NOT NULL,
                    updated_at BIGINT NOT NULL
                ){ENGINE}',
                'CREATE TABLE login_attempts (
                    id {AI},
                    ip VARCHAR(45) NOT NULL,
                    created_at BIGINT NOT NULL
                ){ENGINE}',
                'CREATE INDEX login_attempts_ip ON login_attempts (ip)',
            ],
            // 1.2: compatibility with the addy.io apps
            2 => [
                'ALTER TABLE aliases ADD COLUMN pinned INTEGER NOT NULL DEFAULT 0',
                'ALTER TABLE recipients ADD COLUMN active INTEGER NOT NULL DEFAULT 1',
                'ALTER TABLE recipients ADD COLUMN can_reply_send INTEGER NOT NULL DEFAULT 1',
                'ALTER TABLE api_tokens ADD COLUMN expires_at BIGINT NULL',
            ],
        ];
    }

    public static function latest(): int
    {
        return max(array_keys(self::all()));
    }

    public static function current(Database $db): int
    {
        try {
            return (int)($db->value("SELECT value FROM settings WHERE name = 'schema_version'") ?? 0);
        } catch (\PDOException) {
            return 0;
        }
    }

    public static function run(Database $db): int
    {
        $current = self::current($db);
        $applied = 0;
        foreach (self::all() as $version => $statements) {
            if ($version <= $current) {
                continue;
            }
            foreach ($statements as $sql) {
                $db->pdo->exec(self::translate($db->driver, $sql));
            }
            $db->run("DELETE FROM settings WHERE name = 'schema_version'");
            $db->run("INSERT INTO settings (name, value) VALUES ('schema_version', ?)", [(string)$version]);
            $applied++;
        }
        return $applied;
    }

    private static function translate(string $driver, string $sql): string
    {
        if ($driver === 'mysql') {
            return strtr($sql, [
                '{AI}' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
                '{ENGINE}' => ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ]);
        }
        return strtr($sql, [
            '{AI}' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            '{ENGINE}' => '',
        ]);
    }
}
