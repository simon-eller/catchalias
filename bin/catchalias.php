<?php
declare(strict_types=1);

/*
 * Catchalias – command line / cron job
 *
 *   php bin/catchalias.php process [--limit=100] [--time=240] [-v]   process the mailbox (cron job)
 *   php bin/catchalias.php test [--to=address@example.com]         test IMAP (and SMTP)
 *   php bin/catchalias.php dry-run mail.eml [--full]                 run a mail through locally, send nothing
 *   php bin/catchalias.php migrate                                   create/update the database
 *   php bin/catchalias.php user:password <name>                      set a new password
 *   php bin/catchalias.php user:reset-2fa <name>                     turn off two-factor login
 *   php bin/catchalias.php token:create [name]                       create an API token
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Command line only.\n");
}

require dirname(__DIR__) . '/src/bootstrap.php';

use Catchalias\App;
use Catchalias\Auth;
use Catchalias\Mail\ImapClient;
use Catchalias\Mail\MailException;
use Catchalias\Mail\SmtpClient;
use Catchalias\Migrations;
use Catchalias\Store\Tokens;

$args = array_slice($argv, 1);
$cmd = array_shift($args) ?? 'help';
$opts = [];
$pos = [];
foreach ($args as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) {
        $opts[$m[1]] = $m[2] ?? '1';
    } elseif ($a === '-v') {
        $opts['verbose'] = '1';
    } else {
        $pos[] = $a;
    }
}

$known = ['process', 'test', 'dry-run', 'migrate', 'user:password', 'user:reset-2fa', 'token:create'];
if (!in_array($cmd, $known, true)) {
    echo implode('', array_slice(file(__FILE__), 4, 9));
    exit($cmd === 'help' ? 0 : 1);
}

try {
    $app = App::boot();
    switch ($cmd) {
        case 'process':
            $verbose = isset($opts['verbose']);
            $stats = $app->processor()->run([
                'limit' => (int)($opts['limit'] ?? 200),
                'time' => (int)($opts['time'] ?? 240),
                'log' => static function (string $s) use ($verbose): void {
                    if ($verbose) {
                        echo date('H:i:s'), ' ', $s, "\n";
                    }
                },
            ]);
            if ($verbose || $stats['status'] !== 'ok') {
                echo json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
            }
            exit($stats['status'] === 'error' ? 1 : 0);

        case 'test':
            $imap = new ImapClient($app->config['imap']);
            $imap->connect();
            $folders = $app->processor()->ensureFolders($imap);
            $st = $imap->status($app->config['imap']['inbox'] ?? 'INBOX');
            echo "IMAP OK: {$st['messages']} message(s) in the inbox.\nFolders:\n  " . implode("\n  ", $folders) . "\n";
            $imap->logout();
            if (!empty($opts['to'])) {
                $smtp = new SmtpClient($app->config['smtp']);
                $from = ($app->config['smtp']['envelope_from'] ?? '') ?: $app->config['smtp']['username'];
                $smtp->send($from, [$opts['to']], "From: Catchalias <$from>\r\nTo: <{$opts['to']}>\r\nSubject: Catchalias test mail\r\nDate: " . date('r')
                    . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nSMTP works.\r\n");
                $smtp->quit();
                echo "SMTP OK: test mail sent to {$opts['to']}.\n";
            }
            break;

        case 'dry-run':
            $file = $pos[0] ?? '';
            if (!is_file($file)) {
                throw new RuntimeException('File not found: ' . $file);
            }
            $out = [];
            $result = $app->processor(static function (string $from, array $to, string $data) use (&$out): void {
                $out[] = [$from, $to, $data];
            })->handle((string)file_get_contents($file));
            echo 'Result: ' . json_encode($result, JSON_UNESCAPED_UNICODE) . "\n";
            foreach ($out as [$from, $to, $data]) {
                echo "\n===== MAIL FROM:<$from> RCPT TO:<" . implode('>, <', $to) . "> =====\n";
                echo isset($opts['full']) ? $data : substr($data, 0, (int)strpos($data . "\r\n\r\n", "\r\n\r\n")) . "\r\n\r\n[… show the content with --full]\n";
            }
            echo "\nNote: counters and the log were updated in the database, nothing was sent.\n";
            break;

        case 'migrate':
            $db = $app->db();
            echo 'Schema version: ' . Migrations::current($db) . "\n";
            break;

        case 'user:password':
            $name = $pos[0] ?? '';
            $user = $app->db()->one('SELECT id FROM users WHERE username = ?', [$name]);
            if ($user === null) {
                throw new RuntimeException('User not found.');
            }
            echo 'New password (at least 12 characters): ';
            $pw = trim((string)fgets(STDIN));
            if (strlen($pw) < 12) {
                throw new RuntimeException('Too short.');
            }
            (new Auth($app->db(), ''))->setPassword((int)$user['id'], $pw);
            echo "Password changed.\n";
            break;

        case 'user:reset-2fa':
            $n = $app->db()->run('UPDATE users SET totp_secret = NULL WHERE username = ?', [$pos[0] ?? ''])->rowCount();
            echo $n ? "Two-factor login turned off.\n" : "User not found.\n";
            break;

        case 'token:create':
            echo (new Tokens($app->db()))->create($pos[0] ?? 'CLI') . "\n";
            break;

    }
} catch (MailException $e) {
    fwrite(STDERR, 'Mail error: ' . $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
