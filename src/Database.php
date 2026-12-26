<?php
declare(strict_types=1);

namespace Catchalias;

use PDO;
use PDOException;
use PDOStatement;

/** Thin PDO wrapper for MySQL/MariaDB and SQLite. */
final class Database
{
    public PDO $pdo;
    public string $driver;

    public function __construct(array $cfg)
    {
        $dsn = (string)($cfg['dsn'] ?? '');
        if ($dsn === '') {
            throw new \RuntimeException(t('No database configured (db.dsn).'));
        }
        if (str_starts_with($dsn, 'sqlite:')) {
            $path = substr($dsn, 7);
            if ($path !== ':memory:' && !is_dir(dirname($path))) {
                @mkdir(dirname($path), 0770, true);
            }
        }
        $this->pdo = new PDO($dsn, $cfg['user'] ?? null, $cfg['password'] ?? null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->driver = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($this->driver === 'sqlite') {
            $this->pdo->exec('PRAGMA journal_mode=WAL');
            $this->pdo->exec('PRAGMA busy_timeout=5000');
        } elseif ($this->driver === 'mysql') {
            $this->pdo->exec('SET NAMES utf8mb4');
        }
    }

    public function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        $i = 1;
        foreach ($params as $v) {
            if (is_bool($v)) {
                $st->bindValue($i, (int)$v, PDO::PARAM_INT);
            } elseif (is_int($v)) {
                $st->bindValue($i, $v, PDO::PARAM_INT);
            } elseif ($v === null) {
                $st->bindValue($i, null, PDO::PARAM_NULL);
            } else {
                $st->bindValue($i, (string)$v, PDO::PARAM_STR);
            }
            $i++;
        }
        $st->execute();
        return $st;
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')';
        $this->run($sql, array_values($data));
        return (int)$this->pdo->lastInsertId();
    }

    public function update(string $table, array $data, string $where, array $params = []): int
    {
        $set = implode(', ', array_map(static fn(string $c): string => $c . ' = ?', array_keys($data)));
        return $this->run('UPDATE ' . $table . ' SET ' . $set . ' WHERE ' . $where, [...array_values($data), ...$params])
            ->rowCount();
    }

    public function tx(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $fn(); // nested: part of the outer transaction
        }
        $this->pdo->beginTransaction();
        try {
            $result = $fn();
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public static function isDuplicate(\Throwable $e): bool
    {
        if (!$e instanceof PDOException) {
            return false;
        }
        return (string)$e->getCode() === '23000'
            || str_contains($e->getMessage(), 'UNIQUE')
            || str_contains($e->getMessage(), 'Duplicate');
    }

    /** "?, ?, ?" for IN lists */
    public static function placeholders(int $n): string
    {
        return implode(', ', array_fill(0, max(1, $n), '?'));
    }

    /** Escaping for LIKE with ESCAPE '!' (works in MySQL and SQLite) */
    public static function like(string $s): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s) . '%';
    }
}
