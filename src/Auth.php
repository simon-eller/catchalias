<?php
declare(strict_types=1);

namespace Catchalias;

/** Sessions, login (with optional TOTP), CSRF protection and login throttling. */
final class Auth
{
    private const MAX_ATTEMPTS = 8;
    private const WINDOW = 900;
    private const IDLE = 8 * 3600;

    public function __construct(private Database $db, private string $basePath)
    {
    }

    public function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('catchalias');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $this->basePath === '' ? '/' : $this->basePath . '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        session_start();
        if (isset($_SESSION['uid'], $_SESSION['seen']) && time() - (int)$_SESSION['seen'] > self::IDLE) {
            $this->logout();
            session_start();
        }
        if (isset($_SESSION['uid'])) {
            $_SESSION['seen'] = time();
        }
    }

    public function user(): ?array
    {
        if (empty($_SESSION['uid'])) {
            return null;
        }
        return $this->db->one('SELECT id, username, totp_secret, created_at FROM users WHERE id = ?', [(int)$_SESSION['uid']]);
    }

    public function hasUsers(): bool
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM users') > 0;
    }

    public function throttled(): bool
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at > ?',
            [Util::clientIp(), time() - self::WINDOW]) >= self::MAX_ATTEMPTS;
    }

    /** @return string|null error message, or null on success */
    public function attempt(string $username, string $password, string $code): ?string
    {
        if ($this->throttled()) {
            return t('Too many failed attempts. Please try again in 15 minutes.');
        }
        $user = $this->db->one('SELECT * FROM users WHERE username = ?', [trim($username)]);
        $ok = $user !== null && password_verify($password, (string)$user['password_hash']);
        if ($ok && !empty($user['totp_secret']) && !Totp::verify((string)$user['totp_secret'], $code)) {
            $ok = false;
        }
        if (!$ok) {
            $this->db->insert('login_attempts', ['ip' => Util::clientIp(), 'created_at' => time()]);
            if ($user === null) {
                password_hash($password, PASSWORD_DEFAULT); // equalise timing
            }
            return $user !== null && !empty($user['totp_secret']) && password_verify($password, (string)$user['password_hash'])
                ? t('The verification code is wrong.')
                : t('Wrong username or password.');
        }
        if (password_needs_rehash((string)$user['password_hash'], PASSWORD_DEFAULT)) {
            $this->db->update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [(int)$user['id']]);
        }
        $this->db->run('DELETE FROM login_attempts WHERE ip = ?', [Util::clientIp()]);
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$user['id'];
        $_SESSION['seen'] = time();
        $_SESSION['csrf'] = Util::token(16);
        return null;
    }

    public function createUser(string $username, string $password): int
    {
        return $this->db->insert('users', [
            'username' => trim($username),
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'created_at' => time(),
        ]);
    }

    public function setPassword(int $userId, string $password): void
    {
        $this->db->update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [$userId]);
    }

    public function setTotp(int $userId, ?string $secret): void
    {
        $this->db->update('users', ['totp_secret' => $secret], 'id = ?', [$userId]);
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            session_destroy();
        }
    }

    public function csrf(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = Util::token(16);
        }
        return (string)$_SESSION['csrf'];
    }

    public function checkCsrf(?string $token): bool
    {
        return is_string($token) && !empty($_SESSION['csrf']) && hash_equals((string)$_SESSION['csrf'], $token);
    }

    public function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = [$type, $message];
    }

    /** @return list<array{0:string,1:string}> */
    public function takeFlash(): array
    {
        $f = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $f;
    }
}
