<?php
declare(strict_types=1);

namespace Catchalias\Mail;

/**
 * Minimal IMAP4rev1 client over sockets – needs no ext-imap
 * (which is no longer bundled since PHP 8.4).
 */
final class ImapClient
{
    /** @var resource|null */
    private $stream = null;
    private int $tag = 0;
    /** @var string[] */
    private array $caps = [];
    private ?string $prefix = null;
    private string $delimiter = '.';
    private ?string $selected = null;

    public function __construct(private array $cfg)
    {
    }

    public function connect(): void
    {
        if ($this->stream !== null) {
            return;
        }
        $host = (string)$this->cfg['host'];
        $port = (int)($this->cfg['port'] ?? 993);
        $enc = strtolower((string)($this->cfg['encryption'] ?? 'ssl'));
        $timeout = (int)($this->cfg['timeout'] ?? 30);
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => (bool)($this->cfg['verify_peer'] ?? true),
            'verify_peer_name' => (bool)($this->cfg['verify_peer'] ?? true),
            'peer_name' => $host,
            'SNI_enabled' => true,
        ]]);
        $scheme = $enc === 'ssl' ? 'ssl' : 'tcp';
        $s = @stream_socket_client("$scheme://$host:$port", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) {
            throw new MailException(t('IMAP connection to {host}:{port} failed: {error}', ['host' => $host, 'port' => $port, 'error' => "$errstr ($errno)"]));
        }
        stream_set_timeout($s, $timeout);
        $this->stream = $s;
        $greeting = $this->readLine();
        if (!str_starts_with($greeting, '* OK') && !str_starts_with($greeting, '* PREAUTH')) {
            throw new MailException(t('Unexpected IMAP greeting: {line}', ['line' => $greeting]));
        }
        if ($enc === 'starttls') {
            $this->command('STARTTLS');
            if (!@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new MailException(t('STARTTLS failed.'));
            }
        }
        $this->login((string)$this->cfg['username'], (string)$this->cfg['password']);
        $this->loadCapabilities();
    }

    private function login(string $user, string $pass): void
    {
        try {
            $this->exec(['LOGIN ', self::astring($user), ' ', self::astring($pass)]);
        } catch (MailException $e) {
            throw new MailException(t('IMAP login failed: {error}', ['error' => $e->getMessage()]), false);
        }
    }

    private function loadCapabilities(): void
    {
        $r = $this->command('CAPABILITY');
        foreach ($r['untagged'] as $u) {
            if (stripos($u['line'], '* CAPABILITY ') === 0) {
                $this->caps = array_map('strtoupper', explode(' ', trim(substr($u['line'], 13))));
            }
        }
    }

    public function hasCapability(string $cap): bool
    {
        return in_array(strtoupper($cap), $this->caps, true);
    }

    public function logout(): void
    {
        if ($this->stream === null) {
            return;
        }
        try {
            $this->command('LOGOUT');
        } catch (\Throwable) {
        }
        @fclose($this->stream);
        $this->stream = null;
        $this->selected = null;
    }

    public function __destruct()
    {
        if ($this->stream !== null) {
            @fclose($this->stream);
        }
    }

    // --------------------------------------------------------------- Ordner

    /** Full folder path including namespace prefix (e.g. "INBOX.Catchalias.Forwarded"). */
    public function folderPath(string ...$segments): string
    {
        $this->detectNamespace();
        return $this->prefix . implode($this->delimiter, $segments);
    }

    private function detectNamespace(): void
    {
        if ($this->prefix !== null) {
            return;
        }
        $this->prefix = '';
        if ($this->hasCapability('NAMESPACE')) {
            $r = $this->command('NAMESPACE');
            foreach ($r['untagged'] as $u) {
                if (stripos($u['line'], '* NAMESPACE ') === 0) {
                    $pos = 12;
                    $list = self::parseValue($u['line'], $pos, $u['lit']);
                    if (is_array($list) && is_array($list[0] ?? null)) {
                        $this->prefix = (string)($list[0][0] ?? '');
                        $this->delimiter = (string)($list[0][1] ?? '.') ?: '.';
                        return;
                    }
                }
            }
        }
        $r = $this->command('LIST "" ""');
        foreach ($r['untagged'] as $u) {
            if (preg_match('/^\* LIST \([^)]*\) "(.)"/', $u['line'], $m)) {
                $this->delimiter = $m[1];
            }
        }
    }

    public function ensureFolder(string $path): void
    {
        try {
            $this->command('CREATE ' . self::quote($path));
        } catch (MailException) {
            // probably exists already
        }
        try {
            $this->command('SUBSCRIBE ' . self::quote($path));
        } catch (MailException) {
        }
    }

    /** @return string[] */
    public function listFolders(): array
    {
        $r = $this->command('LIST "" "*"');
        $out = [];
        foreach ($r['untagged'] as $u) {
            if (stripos($u['line'], '* LIST ') !== 0) {
                continue;
            }
            $pos = 7;
            self::parseValue($u['line'], $pos, $u['lit']); // Flags
            self::skipSpace($u['line'], $pos);
            self::parseValue($u['line'], $pos, $u['lit']); // Trenner
            self::skipSpace($u['line'], $pos);
            $name = self::parseValue($u['line'], $pos, $u['lit']);
            if (is_string($name)) {
                $out[] = $name;
            }
        }
        sort($out);
        return $out;
    }

    /** @return array{exists:int,uidvalidity:int} */
    public function select(string $folder): array
    {
        $r = $this->command('SELECT ' . self::quote($folder));
        $info = ['exists' => 0, 'uidvalidity' => 0];
        foreach ($r['untagged'] as $u) {
            if (preg_match('/^\* (\d+) EXISTS/i', $u['line'], $m)) {
                $info['exists'] = (int)$m[1];
            } elseif (preg_match('/UIDVALIDITY (\d+)/i', $u['line'], $m)) {
                $info['uidvalidity'] = (int)$m[1];
            }
        }
        $this->selected = $folder;
        return $info;
    }

    /** @return array{messages:int,unseen:int} */
    public function status(string $folder): array
    {
        $r = $this->command('STATUS ' . self::quote($folder) . ' (MESSAGES UNSEEN)');
        $out = ['messages' => 0, 'unseen' => 0];
        foreach ($r['untagged'] as $u) {
            if (preg_match('/MESSAGES (\d+)/i', $u['line'], $m)) {
                $out['messages'] = (int)$m[1];
            }
            if (preg_match('/UNSEEN (\d+)/i', $u['line'], $m)) {
                $out['unseen'] = (int)$m[1];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ Nachrichten

    /** @return int[] */
    public function search(string $criteria = 'UNDELETED'): array
    {
        $r = $this->command('UID SEARCH ' . $criteria);
        $uids = [];
        foreach ($r['untagged'] as $u) {
            if (stripos($u['line'], '* SEARCH') === 0) {
                foreach (preg_split('/\s+/', trim(substr($u['line'], 8))) as $n) {
                    if (ctype_digit($n)) {
                        $uids[] = (int)$n;
                    }
                }
            }
        }
        sort($uids);
        return $uids;
    }

    /** @return array{uid:int,size:int,flags:string[],raw:string}|null */
    public function fetchMessage(int $uid): ?array
    {
        $rows = $this->fetch((string)$uid, '(UID RFC822.SIZE FLAGS BODY.PEEK[])');
        foreach ($rows as $row) {
            if ((int)($row['UID'] ?? 0) === $uid) {
                return [
                    'uid' => $uid,
                    'size' => (int)($row['RFC822.SIZE'] ?? 0),
                    'flags' => is_array($row['FLAGS'] ?? null) ? $row['FLAGS'] : [],
                    'raw' => (string)($row['BODY[]'] ?? ''),
                ];
            }
        }
        return null;
    }

    /**
     * Header lines for lists.
     * @param int[] $uids
     * @return array<int, array{uid:int,size:int,date:string,flags:string[],headers:string}>
     */
    public function fetchOverview(array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $rows = $this->fetch(implode(',', $uids),
            '(UID RFC822.SIZE INTERNALDATE FLAGS BODY.PEEK[HEADER.FIELDS (FROM TO SUBJECT DATE X-ORIGINAL-TO DELIVERED-TO X-CATCHALIAS-ALIAS)])');
        $out = [];
        foreach ($rows as $row) {
            $uid = (int)($row['UID'] ?? 0);
            if ($uid === 0) {
                continue;
            }
            $headers = '';
            foreach ($row as $k => $v) {
                if (str_starts_with($k, 'BODY[')) {
                    $headers = (string)$v;
                }
            }
            $out[$uid] = [
                'uid' => $uid,
                'size' => (int)($row['RFC822.SIZE'] ?? 0),
                'date' => (string)($row['INTERNALDATE'] ?? ''),
                'flags' => is_array($row['FLAGS'] ?? null) ? $row['FLAGS'] : [],
                'headers' => $headers,
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function fetch(string $set, string $items): array
    {
        $r = $this->command('UID FETCH ' . $set . ' ' . $items);
        $out = [];
        foreach ($r['untagged'] as $u) {
            if (!preg_match('/^\* \d+ FETCH /i', $u['line'], $m)) {
                continue;
            }
            $pos = strlen($m[0]);
            $list = self::parseValue($u['line'], $pos, $u['lit']);
            if (!is_array($list)) {
                continue;
            }
            $map = [];
            for ($i = 0; $i + 1 < count($list); $i += 2) {
                $map[strtoupper((string)$list[$i])] = $list[$i + 1];
            }
            $out[] = $map;
        }
        return $out;
    }

    public function move(int $uid, string $folder): void
    {
        if ($this->hasCapability('MOVE')) {
            $this->command('UID MOVE ' . $uid . ' ' . self::quote($folder));
            return;
        }
        $this->command('UID COPY ' . $uid . ' ' . self::quote($folder));
        $this->delete($uid);
    }

    public function copy(int $uid, string $folder): void
    {
        $this->command('UID COPY ' . $uid . ' ' . self::quote($folder));
    }

    public function delete(int $uid): void
    {
        $this->command('UID STORE ' . $uid . ' +FLAGS.SILENT (\\Deleted)');
        if ($this->hasCapability('UIDPLUS')) {
            $this->command('UID EXPUNGE ' . $uid);
        } else {
            $this->command('EXPUNGE');
        }
    }

    /** Deletes several messages in the selected folder. @param int[] $uids */
    public function deleteMany(array $uids): void
    {
        foreach (array_chunk($uids, 200) as $chunk) {
            $set = implode(',', $chunk);
            $this->command('UID STORE ' . $set . ' +FLAGS.SILENT (\\Deleted)');
            if ($this->hasCapability('UIDPLUS')) {
                $this->command('UID EXPUNGE ' . $set);
            } else {
                $this->command('EXPUNGE');
            }
        }
    }

    public function append(string $folder, string $raw, string $flags = '(\\Seen)'): void
    {
        $raw = preg_replace("/\r?\n/", "\r\n", $raw) ?? $raw;
        $this->exec(['APPEND ', self::quote($folder), ' ', $flags, ' ', ['literal' => $raw]]);
    }

    // ---------------------------------------------------------- Protokoll

    /** @return array{status:string,text:string,untagged:list<array{line:string,lit:string[]}>} */
    public function command(string $cmd): array
    {
        return $this->exec([$cmd]);
    }

    /**
     * @param array<int, string|array{literal:string}> $parts
     * @return array{status:string,text:string,untagged:list<array{line:string,lit:string[]}>}
     */
    private function exec(array $parts): array
    {
        if ($this->stream === null) {
            throw new MailException(t('IMAP not connected.'));
        }
        $tag = 'A' . str_pad((string)++$this->tag, 4, '0', STR_PAD_LEFT);
        $buffer = $tag . ' ';
        foreach ($parts as $part) {
            if (is_array($part)) {
                $data = $part['literal'];
                $this->write($buffer . '{' . strlen($data) . "}\r\n");
                $buffer = '';
                $cont = $this->readLine();
                if (!str_starts_with($cont, '+')) {
                    throw new MailException(t('Server refused literal: {line}', ['line' => $cont]));
                }
                $buffer = $data;
                continue;
            }
            $buffer .= $part;
        }
        $this->write($buffer . "\r\n");

        $untagged = [];
        while (true) {
            [$line, $lit] = $this->readResponseLine();
            if (str_starts_with($line, $tag . ' ')) {
                $rest = substr($line, strlen($tag) + 1);
                $sp = strpos($rest, ' ');
                $status = strtoupper($sp === false ? $rest : substr($rest, 0, $sp));
                $text = $sp === false ? '' : substr($rest, $sp + 1);
                if ($status !== 'OK') {
                    throw new MailException("IMAP $status: $text", true);
                }
                return ['status' => $status, 'text' => $text, 'untagged' => $untagged];
            }
            $untagged[] = ['line' => $line, 'lit' => $lit];
        }
    }

    /** Reads one logical response line; literals are replaced by \0n\0. @return array{0:string,1:string[]} */
    private function readResponseLine(): array
    {
        $line = '';
        $lits = [];
        while (true) {
            $chunk = $this->readLine(true);
            if (preg_match('/\{(\d+)\+?\}\r\n$/', $chunk, $m)) {
                $line .= substr($chunk, 0, -strlen($m[0]));
                $lits[] = $this->readBytes((int)$m[1]);
                $line .= "\0" . (count($lits) - 1) . "\0";
                continue;
            }
            $line .= rtrim($chunk, "\r\n");
            return [$line, $lits];
        }
    }

    private function readLine(bool $raw = false): string
    {
        $line = fgets($this->stream);
        if ($line === false) {
            $meta = stream_get_meta_data($this->stream);
            throw new MailException(!empty($meta['timed_out']) ? t('IMAP timeout.') : t('IMAP connection closed.'));
        }
        return $raw ? $line : rtrim($line, "\r\n");
    }

    private function readBytes(int $n): string
    {
        $data = '';
        while (strlen($data) < $n) {
            $chunk = fread($this->stream, min(65536, $n - strlen($data)));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->stream);
                if (!empty($meta['timed_out']) || feof($this->stream)) {
                    throw new MailException(t('IMAP connection closed while reading.'));
                }
                continue;
            }
            $data .= $chunk;
        }
        return $data;
    }

    private function write(string $data): void
    {
        $len = strlen($data);
        $done = 0;
        while ($done < $len) {
            $w = @fwrite($this->stream, substr($data, $done, 65536));
            if ($w === false || $w === 0) {
                throw new MailException(t('IMAP write error.'));
            }
            $done += $w;
        }
    }

    // -------------------------------------------------------- Parser

    /** Parses an IMAP value at $pos (atom, string, literal, NIL, list). */
    public static function parseValue(string $s, int &$pos, array $lits): mixed
    {
        self::skipSpace($s, $pos);
        $len = strlen($s);
        if ($pos >= $len) {
            return null;
        }
        $c = $s[$pos];
        if ($c === '(') {
            $pos++;
            $list = [];
            while (true) {
                self::skipSpace($s, $pos);
                if ($pos >= $len) {
                    return $list;
                }
                if ($s[$pos] === ')') {
                    $pos++;
                    return $list;
                }
                $list[] = self::parseValue($s, $pos, $lits);
            }
        }
        if ($c === '"') {
            $pos++;
            $out = '';
            while ($pos < $len && $s[$pos] !== '"') {
                if ($s[$pos] === '\\' && $pos + 1 < $len) {
                    $pos++;
                }
                $out .= $s[$pos++];
            }
            $pos++;
            return $out;
        }
        if ($c === "\0") {
            $end = strpos($s, "\0", $pos + 1);
            $idx = (int)substr($s, $pos + 1, $end - $pos - 1);
            $pos = $end + 1;
            return $lits[$idx] ?? '';
        }
        // atom (including BODY[HEADER.FIELDS (A B)]<0>)
        $start = $pos;
        while ($pos < $len) {
            $ch = $s[$pos];
            if ($ch === '[') {
                $close = strpos($s, ']', $pos);
                $pos = $close === false ? $len : $close + 1;
                continue;
            }
            if ($ch === ' ' || $ch === '(' || $ch === ')' || $ch === "\0") {
                break;
            }
            $pos++;
        }
        $atom = substr($s, $start, $pos - $start);
        return strtoupper($atom) === 'NIL' ? null : $atom;
    }

    private static function skipSpace(string $s, int &$pos): void
    {
        $len = strlen($s);
        while ($pos < $len && $s[$pos] === ' ') {
            $pos++;
        }
    }

    public static function quote(string $s): string
    {
        return '"' . addcslashes($s, '"\\') . '"';
    }

    /** For LOGIN: quoted string, or literal for special characters. */
    private static function astring(string $s): string|array
    {
        if (preg_match('/[\x00-\x1f\x7f-\xff]/', $s)) {
            return ['literal' => $s];
        }
        return self::quote($s);
    }
}
