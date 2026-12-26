<?php
declare(strict_types=1);

namespace Catchalias\Mail;

/** Lean SMTP client (SSL/STARTTLS, AUTH PLAIN/LOGIN); the connection is reused. */
final class SmtpClient
{
    /** @var resource|null */
    private $stream = null;
    /** @var array<string,string> */
    private array $ext = [];

    public function __construct(private array $cfg)
    {
    }

    /**
     * @param string[] $recipients
     * @throws MailException
     */
    public function send(string $envelopeFrom, array $recipients, string $data): void
    {
        if ($recipients === []) {
            throw new MailException(t('No recipients given.'), false);
        }
        $this->connect();
        try {
            $mail = 'MAIL FROM:<' . self::clean($envelopeFrom) . '>';
            if (isset($this->ext['8BITMIME']) && preg_match('/[\x80-\xff]/', $data)) {
                $mail .= ' BODY=8BITMIME';
            }
            $this->expect($mail, [250]);
            $accepted = 0;
            $errors = [];
            foreach ($recipients as $rcpt) {
                [$code, $text] = $this->cmd('RCPT TO:<' . self::clean($rcpt) . '>');
                if ($code === 250 || $code === 251) {
                    $accepted++;
                } else {
                    $errors[] = "$rcpt: $code $text";
                }
            }
            if ($accepted === 0) {
                $this->cmd('RSET');
                $permanent = !preg_grep('/: 4\d\d /', $errors);
                throw new MailException(t('Recipients rejected: {error}', ['error' => implode('; ', $errors)]), !$permanent);
            }
            $this->expect('DATA', [354]);
            $this->write(self::dotStuff($data) . ".\r\n");
            [$code, $text] = $this->read();
            if ($code !== 250) {
                throw new MailException(t('Message rejected: {error}', ['error' => "$code $text"]), $code < 500);
            }
            if ($errors !== []) {
                // partially delivered – report as a warning, but do not retry
                throw new MailException(t('Partially rejected: {error}', ['error' => implode('; ', $errors)]), false, 1);
            }
        } catch (MailException $e) {
            if ($e->getCode() !== 1) {
                $this->reset();
            }
            throw $e;
        }
    }

    private function connect(): void
    {
        if ($this->stream !== null) {
            if (!feof($this->stream)) {
                return;
            }
            $this->stream = null;
        }
        $host = (string)$this->cfg['host'];
        $port = (int)($this->cfg['port'] ?? 465);
        $enc = strtolower((string)($this->cfg['encryption'] ?? 'ssl'));
        $timeout = (int)($this->cfg['timeout'] ?? 30);
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => (bool)($this->cfg['verify_peer'] ?? true),
            'verify_peer_name' => (bool)($this->cfg['verify_peer'] ?? true),
            'peer_name' => $host,
            'SNI_enabled' => true,
        ]]);
        $s = @stream_socket_client(($enc === 'ssl' ? 'ssl' : 'tcp') . "://$host:$port", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) {
            throw new MailException(t('SMTP connection to {host}:{port} failed: {error}', ['host' => $host, 'port' => $port, 'error' => "$errstr ($errno)"]));
        }
        stream_set_timeout($s, $timeout);
        $this->stream = $s;
        [$code, $text] = $this->read();
        if ($code !== 220) {
            $this->stream = null;
            throw new MailException(t('Unexpected SMTP greeting: {line}', ['line' => "$code $text"]));
        }
        $this->ehlo();
        if ($enc === 'starttls') {
            $this->expect('STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new MailException(t('SMTP STARTTLS failed.'));
            }
            $this->ehlo();
        }
        $user = (string)($this->cfg['username'] ?? '');
        if ($user !== '') {
            $pass = (string)($this->cfg['password'] ?? '');
            $auth = strtoupper($this->ext['AUTH'] ?? '');
            try {
                if ($auth === '' || str_contains($auth, 'PLAIN')) {
                    $this->expect('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $pass), [235]);
                } else {
                    $this->expect('AUTH LOGIN', [334]);
                    $this->expect(base64_encode($user), [334]);
                    $this->expect(base64_encode($pass), [235]);
                }
            } catch (MailException $e) {
                $this->reset();
                throw new MailException(t('SMTP login failed: {error}', ['error' => $e->getMessage()]), false);
            }
        }
    }

    private function ehlo(): void
    {
        $helo = (string)($this->cfg['helo'] ?? '') ?: (gethostname() ?: 'localhost');
        [$code, $text, $lines] = $this->cmd('EHLO ' . $helo);
        if ($code !== 250) {
            $this->expect('HELO ' . $helo, [250]);
            return;
        }
        $this->ext = [];
        foreach (array_slice($lines, 1) as $l) {
            $parts = explode(' ', trim($l), 2);
            $this->ext[strtoupper($parts[0])] = $parts[1] ?? '';
        }
    }

    public function quit(): void
    {
        if ($this->stream !== null) {
            try {
                $this->cmd('QUIT');
            } catch (\Throwable) {
            }
            @fclose($this->stream);
            $this->stream = null;
        }
    }

    private function reset(): void
    {
        if ($this->stream !== null) {
            try {
                $this->cmd('RSET');
            } catch (\Throwable) {
                @fclose($this->stream);
                $this->stream = null;
            }
        }
    }

    private function expect(string $line, array $codes): array
    {
        $r = $this->cmd($line);
        if (!in_array($r[0], $codes, true)) {
            $shown = str_starts_with($line, 'AUTH') || !preg_match('/^[A-Z]/', $line) ? '***' : $line;
            throw new MailException("SMTP $shown → {$r[0]} {$r[1]}", $r[0] < 500 || $r[0] === 0);
        }
        return $r;
    }

    /** @return array{0:int,1:string,2:string[]} */
    private function cmd(string $line): array
    {
        $this->write($line . "\r\n");
        return $this->read();
    }

    /** @return array{0:int,1:string,2:string[]} */
    private function read(): array
    {
        $lines = [];
        while (true) {
            $l = fgets($this->stream, 4096);
            if ($l === false) {
                $this->stream = null;
                throw new MailException(t('SMTP connection closed.'));
            }
            $l = rtrim($l, "\r\n");
            $lines[] = substr($l, 4);
            if (strlen($l) < 4 || $l[3] !== '-') {
                return [(int)substr($l, 0, 3), implode(' ', $lines), $lines];
            }
        }
    }

    private function write(string $data): void
    {
        if ($this->stream === null) {
            throw new MailException(t('SMTP not connected.'));
        }
        $len = strlen($data);
        $done = 0;
        while ($done < $len) {
            $w = @fwrite($this->stream, substr($data, $done, 65536));
            if ($w === false || $w === 0) {
                $this->stream = null;
                throw new MailException(t('SMTP write error.'));
            }
            $done += $w;
        }
    }

    public static function dotStuff(string $data): string
    {
        $data = preg_replace("/\r?\n/", "\r\n", $data) ?? $data;
        if (!str_ends_with($data, "\r\n")) {
            $data .= "\r\n";
        }
        if (str_starts_with($data, '.')) {
            $data = '.' . $data;
        }
        return str_replace("\r\n.", "\r\n..", $data);
    }

    private static function clean(string $addr): string
    {
        return str_replace(["\r", "\n", '<', '>', ' '], '', $addr);
    }

    public function __destruct()
    {
        if ($this->stream !== null) {
            @fclose($this->stream);
        }
    }
}
