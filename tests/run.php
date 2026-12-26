<?php
declare(strict_types=1);

/*
 * Tests: php tests/run.php
 * Starts a fake IMAP/SMTP server (Python 3) for the end-to-end test.
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use Catchalias\App;
use Catchalias\Database;
use Catchalias\Mail\Address;
use Catchalias\Mail\Banner;
use Catchalias\Mail\Bounce;
use Catchalias\Mail\Header;
use Catchalias\Mail\ImapClient;
use Catchalias\Mail\Inspector;
use Catchalias\Mail\MimePart;
use Catchalias\Mail\Processor;
use Catchalias\Mail\Spf;
use Catchalias\Mail\TrackerBlocker;
use Catchalias\Migrations;
use Catchalias\Settings;
use Catchalias\Store\Aliases;
use Catchalias\Store\Blocklist;
use Catchalias\Store\Contacts;
use Catchalias\Store\Recipients;
use Catchalias\Totp;

$passed = 0;
$failed = 0;
function check(string $name, bool $ok, string $info = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ✓ $name\n";
    } else {
        $failed++;
        echo "  ✗ $name" . ($info !== '' ? "\n      → $info" : '') . "\n";
    }
}
function section(string $s): void
{
    echo "\n$s\n";
}

// ---------------------------------------------------------------- Fixtures
$domain = 'a.example.at';
$multipart = "Return-Path: <news@shop.example>\r\n"
    . "Received: from localhost (localhost [127.0.0.1]) by mx1.hosting.example (Postfix) with ESMTP id 1; Fri, 25 Dec 2026 10:00:00 +0100\r\n"
    . "Received: from mail-out.shop.example (mail-out.shop.example [198.51.100.7]) by mx1.hosting.example (Postfix) with ESMTPS id 2 for <shop@$domain>; Fri, 25 Dec 2026 10:00:00 +0100\r\n"
    . "Received: from fake (fake [203.0.113.99]) by mx.evil.example; Fri, 25 Dec 2026 09:00:00 +0100\r\n"
    . "DKIM-Signature: v=1; a=rsa-sha256; d=shop.example; s=x; b=abc\r\n"
    . "From: =?UTF-8?Q?Shop_M=C3=BCller?= <news@shop.example>\r\n"
    . "To: shop@$domain\r\n"
    . "Cc: Freund <freund@example.org>\r\n"
    . "Subject: =?UTF-8?B?R3Jvw59lciBTYWxlIPCfjoE=?=\r\n"
    . "Date: Fri, 25 Dec 2026 10:00:00 +0100\r\n"
    . "Message-ID: <abc123@shop.example>\r\n"
    . "Disposition-Notification-To: news@shop.example\r\n"
    . "List-Unsubscribe: <mailto:unsub@list.shop.example?subject=unsubscribe>, <https://shop.example/u/1>\r\n"
    . "MIME-Version: 1.0\r\n"
    . "Content-Type: multipart/mixed; boundary=\"outer\"\r\n\r\n"
    . "This is a multi-part message.\r\n"
    . "--outer\r\n"
    . "Content-Type: multipart/alternative; boundary=inner\r\n\r\n"
    . "--inner\r\n"
    . "Content-Type: text/plain; charset=ISO-8859-1\r\n"
    . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
    . "Hallo J=F6rg,\r\nunser Angebot!\r\n"
    . "--inner\r\n"
    . "Content-Type: text/html; charset=utf-8\r\n"
    . "Content-Transfer-Encoding: base64\r\n\r\n"
    . chunk_split(base64_encode('<html><body class="x"><p>Hallo Jörg</p><img src="https://cdn.shop.example/logo.png" width="120" height="40">'
        . '<img src="https://shop.us1.list-manage.com/track/open.php?u=1&amp;id=2" width="1" height="1">'
        . '<img src="https://t.example.net/x.gif" style="width:1px;height:1px;border:0">'
        . '<img src="cid:inline1" width="1" height="1"></body></html>'), 76, "\r\n")
    . "--inner--\r\n"
    . "--outer\r\n"
    . "Content-Type: application/pdf; name=\"rechnung.pdf\"\r\n"
    . "Content-Disposition: attachment; filename=\"rechnung.pdf\"\r\n"
    . "Content-Transfer-Encoding: base64\r\n\r\n"
    . "JVBERi0xLjQKJcOkw7zDtsOfCg==\r\n"
    . "--outer--\r\n";

// =============================================================== unit tests
section('MIME');
$m = MimePart::parse($multipart);
check('Byte-exact round trip', $m->toString() === $multipart);
check('Subject decoded', $m->decodedHeader('Subject') === 'Großer Sale 🎁', $m->decodedHeader('Subject'));
$tp = $m->textParts();
check('2 text parts, attachment ignored', count($tp) === 2);
check('Latin-1 → UTF-8', str_contains($tp[0]->text(), 'Jörg'), $tp[0]->text());
check('Base64 HTML decoded', str_contains($tp[1]->text(), 'Hallo Jörg'));
$noTrail = "Subject: x\r\n\r\nbody without newline";
check('Round trip without trailing newline', MimePart::parse($noTrail)->toString() === $noTrail);
$lf = "Subject: x\nContent-Type: text/plain\n\nZeile1\nZeile2\n";
check('LF becomes CRLF', MimePart::parse($lf)->toString() === str_replace("\n", "\r\n", $lf));
$p = MimePart::parse("Content-Type: text/plain; charset=us-ascii\r\n\r\nalt");
$p->setText("Neu äöü\nzweite Zeile");
check('setText encodes UTF-8 QP', str_contains($p->toString(), 'charset=utf-8') && MimePart::parse($p->toString())->text() === "Neu äöü\r\nzweite Zeile");
check('Signed mail is protected', MimePart::parse("Content-Type: multipart/signed; boundary=b\r\n\r\n--b\r\n\r\nx\r\n--b--\r\n")->isProtected());

section('Headers & addresses');
check('Q word with underscore', Header::decode('=?iso-8859-1?q?J=F6rg_M=FCller?=') === 'Jörg Müller');
check('Adjacent encoded words', Header::decode('=?UTF-8?B?SGFs?= =?UTF-8?B?bG8=?=') === 'Hallo');
$list = Address::parseList('"Müller, Hans" <Hans@Example.org>, b@x.de (Bernd), Gruppe: c@y.de, d@z.de;, =?UTF-8?Q?J=C3=B6rg?= <j@w.at>');
check('Address list parsed (5)', count($list) === 5, json_encode($list));
check('Name with comma + lowercase', ($list[0]['name'] ?? '') === 'Müller, Hans' && $list[0]['email'] === 'hans@example.org');
check('Comment as name', ($list[1]['name'] ?? '') === 'Bernd');
check('Encoded-Word-Name', ($list[4]['name'] ?? '') === 'Jörg');
check('formatAddress encodes umlauts', Header::formatAddress('Jörg', 'j@w.at') === '=?UTF-8?B?SsO2cmc=?= <j@w.at>');
check('formatAddress quotes special characters', Header::formatAddress('A, B', 'a@b.de') === '"A, B" <a@b.de>');
$folded = Header::fold('Subject', str_repeat('wort ', 40));
check('Folding ≤ 78 characters', max(array_map('strlen', explode("\r\n", $folded))) <= 78);
check('Folding is lossless', preg_replace('/\r\n(?=[ \t])/', '', $folded) === 'Subject: ' . str_repeat('wort ', 40));

section('Inspector');
$targets = Inspector::targets($m, [$domain]);
check('Target from Received "for"', $targets === ["shop@$domain"], json_encode($targets));
check('Client IP from own MX (forged hop ignored)', Inspector::clientIp($m, 'hosting.example') === '198.51.100.7', (string)Inspector::clientIp($m, 'hosting.example'));
check('Envelope sender', Inspector::envelopeSender($m) === 'news@shop.example');
$m2 = MimePart::parse("To: x@other.de, Shop <SHOP+abc@$domain>\r\nCc: catchall@$domain\r\n\r\nx");
check('Fallback to To/Cc, catch-all excluded', Inspector::targets($m2, [$domain], ["catchall@$domain"]) === ["shop+abc@$domain"]);
$ar = MimePart::parse("Authentication-Results: mx1.hosting.example; spf=pass smtp.mailfrom=a.de; dkim=pass; dmarc=fail\r\nAuthentication-Results: evil; spf=pass\r\n\r\n");
check('Authentication-Results only from trusted ID', Inspector::authResults($ar, 'mx1.hosting.example')['dmarc'] === 'fail' && Inspector::authResults($ar, 'other') === []);

section('Tracking pixels');
$r = TrackerBlocker::clean($tp[1]->text());
check('2 trackers removed', $r['count'] === 2, json_encode($r['hosts']));
check('Logo kept', str_contains($r['html'], 'logo.png'));
check('cid: image kept', str_contains($r['html'], 'cid:inline1'));
check('Hosts reported', in_array('shop.us1.list-manage.com', $r['hosts'], true));
$keep = TrackerBlocker::clean('<img src="https://x.de/a.png" width="16" height="16"><img src="https://x.de/b.png"><IMG SRC=\'https://awstrack.me/I0/abc\' alt=">">');
check('16px icon and image without size kept, SES pixel removed', $keep['count'] === 1 && str_contains($keep['html'], 'a.png') && str_contains($keep['html'], 'b.png'), $keep['html']);
check('Hidden images', TrackerBlocker::clean('<img src="https://x.de/p" style="display: none">')['count'] === 1);

section('Banner');
$info = ['alias' => "shop@$domain", 'sender' => 'news@shop.example', 'manage_url' => 'https://x/aliases/1', 'trackers' => 2, 'tracker_hosts' => ['a.com'], 'warning' => null, 'cc' => null];
$html = Banner::insertHtml('<html><body class="x"><p>Hi</p></body></html>', Banner::html($info), 'top');
check('HTML banner after <body>', str_starts_with($html, '<html><body class="x"><!--catchalias-banner-->'));
$quoted = '<p>Danke!</p><blockquote>' . preg_replace('/<!--\/?catchalias-banner-->/', '', $html) . '</blockquote>';
check('Banner removed from reply (also without comments)', !str_contains(Banner::stripHtml($quoted), 'Catchalias') && str_contains(Banner::stripHtml($quoted), 'Hi'));
$text = "Danke!\r\n\r\n> " . str_replace("\r\n", "\r\n> ", Banner::text($info)) . "Original";
check('Text banner removed from reply', !str_contains(Banner::stripText($text), '[Catchalias]') && str_contains(Banner::stripText($text), 'Original'));

section('SPF');
$dns = [
    'TXT shop.example' => ['v=spf1 ip4:198.51.100.0/24 include:_spf.esp.example -all'],
    'TXT _spf.esp.example' => ['v=spf1 ip6:2001:db8::/32 a:mx.esp.example ~all'],
    'A mx.esp.example' => ['192.0.2.10'],
    'TXT mx.example' => ['v=spf1 mx -all'],
    'MX mx.example' => [[10, 'mail.mx.example']],
    'A mail.mx.example' => ['192.0.2.55'],
    'TXT redir.example' => ['v=spf1 redirect=shop.example'],
    'TXT macro.example' => ['v=spf1 exists:%{i}.x.example -all'],
    'TXT loop.example' => ['v=spf1 include:loop.example -all'],
];
$spf = new Spf(static fn(string $n, string $t): array => $dns["$t $n"] ?? []);
check('ip4 network → pass', $spf->check('198.51.100.7', 'shop.example') === 'pass');
check('include + ip6 → pass', $spf->check('2001:db8::1', 'shop.example') === 'pass');
check('include + a → pass', $spf->check('192.0.2.10', 'shop.example') === 'pass');
check('foreign IP → fail', $spf->check('203.0.113.1', 'shop.example') === 'fail');
check('mx mechanism', $spf->check('192.0.2.55', 'mx.example') === 'pass');
check('redirect', $spf->check('198.51.100.9', 'redir.example') === 'pass');
check('no SPF → none', $spf->check('1.2.3.4', 'nospf.example') === 'none');
check('macros → permerror', $spf->check('1.2.3.4', 'macro.example') === 'permerror');
check('infinite loop → permerror', $spf->check('1.2.3.4', 'loop.example') === 'permerror');
check('CIDR /0 and /31', Spf::cidrMatch('10.1.2.3', '0.0.0.0', 0) && Spf::cidrMatch('10.0.0.1', '10.0.0.0', 31) && !Spf::cidrMatch('10.0.0.2', '10.0.0.0', 31));

section('Bounce & TOTP');
$dsn = MimePart::parse(Bounce::build('news@shop.example', "old@$domain", $m, $domain));
check('DSN is multipart/report', $dsn->contentType() === 'multipart/report' && Inspector::isBounce(MimePart::parse(str_replace('From: Mail', "Return-Path: <>\r\nFrom: Mail", $dsn->toString()))));
$fails = Inspector::dsnFailures($dsn);
check('DSN contains 5.1.1 for alias', ($fails[0]['recipient'] ?? '') === "old@$domain" && $fails[0]['status'] === '5.1.1', json_encode($fails));
check('TOTP RFC 6238 test vector', Totp::code(Totp::base32Encode('12345678901234567890'), 59) === '287082');
check('TOTP verify ±30 s', Totp::verify('JBSWY3DPEHPK3PXP', Totp::code('JBSWY3DPEHPK3PXP', time() - 30)));

section('Translations');
require __DIR__ . '/i18n_keys.php';
$keys = catchalias_i18n_keys();
foreach (glob(dirname(__DIR__) . '/lang/*.php') as $langFile) {
    $map = require $langFile;
    $missing = array_diff($keys, array_keys($map));
    check(basename($langFile) . ' covers all ' . count($keys) . ' strings', $missing === [], implode(' | ', array_slice($missing, 0, 5)));
    $badPlaceholders = [];
    foreach ($map as $en => $tr) {
        preg_match_all('/\{[a-z\/]+\}/', $en, $a);
        preg_match_all('/\{[a-z\/]+\}/', $tr, $b);
        sort($a[0]);
        sort($b[0]);
        if ($a[0] !== $b[0]) {
            $badPlaceholders[] = $en;
        }
    }
    check(basename($langFile) . ': placeholders match', $badPlaceholders === [], implode(' | ', $badPlaceholders));
}
check('English is the default', \Catchalias\I18n::locale() === 'en' && t('Dashboard') === 'Dashboard');
\Catchalias\I18n::setLocale('de');
check('German on request', t('Dashboard') === 'Übersicht' && t('{n} min ago', ['n' => 5]) === 'vor 5 Min.');
check('German banner', str_contains(Banner::text($info), '[Catchalias] An shop@'));
\Catchalias\I18n::setLocale('xx');
check('Unknown language falls back to English', \Catchalias\I18n::locale() === 'en' && t('Dashboard') === 'Dashboard');

// ======================================================== end-to-end test
section('End to end (fake IMAP/SMTP)');
$capture = sys_get_temp_dir() . '/catchalias_smtp_' . getmypid() . '.jsonl';
@unlink($capture);
$imapPort = 14300 + random_int(0, 500);
$smtpPort = 12500 + random_int(0, 500);
$proc = proc_open(['python3', __DIR__ . '/fake_mail_server.py', (string)$imapPort, (string)$smtpPort, $capture], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$ready = fgets($pipes[1]);
if (trim((string)$ready) !== 'ready') {
    echo "Fake server does not start: " . stream_get_contents($pipes[2]) . "\n";
    exit(1);
}

$dbFile = sys_get_temp_dir() . '/catchalias_test_' . getmypid() . '.sqlite';
@unlink($dbFile);
$pass = "p\"ss\\wörd";
$config = [
    'app' => ['base_url' => 'https://alias.example.at', 'secret' => str_repeat('s', 40)],
    'db' => ['dsn' => 'sqlite:' . $dbFile],
    'domains' => [$domain],
    'imap' => ['host' => '127.0.0.1', 'port' => $imapPort, 'encryption' => 'none', 'username' => "catchall@$domain", 'password' => $pass, 'folder_root' => 'Catchalias'],
    'smtp' => ['host' => '127.0.0.1', 'port' => $smtpPort, 'encryption' => 'none', 'username' => "catchall@$domain", 'password' => $pass],
    'mail' => ['catchall_address' => "catchall@$domain", 'mx_hostname_suffix' => 'hosting.example'],
];
$db = new Database($config['db']);
Migrations::run($db);
$settings = new Settings($db);
$recipients = new Recipients($db);
$recipients->add('me@real.example', 'Me', [$domain], true);
$aliases = new Aliases($db);
(new Blocklist($db))->add('spammer.example');
$dead = $aliases->create('deaktiviert', $domain);
$aliases->setStatus((int)$dead['id'], 'inactive');
$gone = $aliases->create('weg', $domain);
$aliases->setStatus((int)$gone['id'], 'deleted');
$settings->set('inactive_action', 'discard');

$processor = new Processor($db, $settings, $config, $spf);
$imap = new ImapClient($config['imap']);
$imap->connect();
check('IMAP login with literal password', true);
$folders = $processor->ensureFolders($imap);
check('Folders with namespace prefix', $folders['forwarded'] === 'INBOX.Catchalias.Forwarded', $folders['forwarded']);

$plain = static fn(string $from, string $to, string $subject, string $extra = ''): string =>
    "Return-Path: <$from>\r\nReceived: from out.shop.example (out.shop.example [198.51.100.8]) by mx1.hosting.example (Postfix) with ESMTPS id 9 for <$to>; Fri, 25 Dec 2026 11:00:00 +0100\r\n"
    . "From: <$from>\r\nTo: <$to>\r\nSubject: $subject\r\nMessage-ID: <" . bin2hex(random_bytes(4)) . "@x>\r\n$extra\r\nInhalt\r\n";

$imap->append('INBOX', $multipart);                                                        // 1 new alias (catch-all) → forward
$imap->append('INBOX', $plain('promo@news.spammer.example', "shop@$domain", 'Spam'));      // 2 blocklist (subdomain)
$imap->append('INBOX', $plain('news@shop.example', "deaktiviert@$domain", 'Deaktiviert')); // 3 discard silently
$imap->append('INBOX', $plain('news@shop.example', "weg@$domain", 'Geloescht'));           // 4 Bounce (SPF pass)
$imap->append('INBOX', str_replace('[198.51.100.8]', '[203.0.113.50]', $plain('fake@shop.example', "weg@$domain", 'Gefaelscht'))); // 5 SPF fail → no bounce
$imap->append('INBOX', "From: Hosting <info@hosting.example>\r\nTo: catchall@$domain\r\nSubject: Notice\r\n\r\nx\r\n"); // 6 other
$imap->logout();

$stats = $processor->run(['time' => 30]);
check('Run without errors', $stats['status'] === 'ok' && $stats['errors'] === 0, json_encode($stats));
$sent = array_map(static fn(string $l): array => json_decode($l, true), file($capture, FILE_IGNORE_NEW_LINES) ?: []);
check('2 mails sent (forward + bounce)', count($sent) === 2, (string)count($sent));

$fwd = null;
$bounce = null;
foreach ($sent as $s) {
    if ($s['to'] === ['me@real.example']) {
        $fwd = $s;
    }
    if ($s['to'] === ['news@shop.example']) {
        $bounce = $s;
    }
}
$shop = $aliases->findByEmail("shop@$domain");
check('Alias created via catch-all', $shop !== null && $shop['created_via'] === 'catchall');
if ($fwd) {
    $fm = MimePart::parse($fwd['data']);
    $from = Address::first($fm->header('From'));
    $contact = (new Contacts($db))->forAlias((int)$shop['id'])[0] ?? null;
    check('Envelope from = catch-all mailbox', $fwd['from'] === "catchall@$domain");
    check('From = secret reply address', $contact && $from['email'] === "shop+{$contact['token']}@$domain", (string)($from['email'] ?? ''));
    check('Sender name readable', str_contains($from['name'], 'Shop Müller') && str_contains($from['name'], 'news at shop.example'), $from['name']);
    check('DKIM/Received removed', !$fm->hasHeader('DKIM-Signature') && !$fm->hasHeader('Received'));
    check('Read receipt removed', !$fm->hasHeader('Disposition-Notification-To'));
    check('Cc hidden, To = alias', $fm->header('To') === "shop@$domain" && !$fm->hasHeader('Cc') && $fm->hasHeader('X-Catchalias-Original-Cc'));
    check('Message-ID kept (threading)', $fm->header('Message-ID') === '<abc123@shop.example>');
    check('List-Unsubscribe via alias', str_contains((string)$fm->header('List-Unsubscribe'), "<mailto:shop+unsub=list.shop.example@$domain?subject=unsubscribe>"), (string)$fm->header('List-Unsubscribe'));
    $parts = $fm->textParts();
    $htmlOut = $parts[1]->text();
    check('Trackers removed from forwarded HTML', !str_contains($htmlOut, 'track/open') && !str_contains($htmlOut, 'x.gif') && str_contains($htmlOut, 'logo.png'));
    check('Banner in HTML and text', str_contains($htmlOut, '2 tracking pixels removed') && str_contains($parts[0]->text(), "[Catchalias] To shop@$domain"));
    check('Attachment unchanged', str_contains($fwd['data'], 'JVBERi0xLjQKJcOkw7zDtsOfCg=='));
    check('Counters updated', (int)$aliases->find((int)$shop['id'])['emails_forwarded'] === 1 && (int)$aliases->find((int)$shop['id'])['trackers_blocked'] === 2);
}
if ($bounce) {
    $bm = MimePart::parse($bounce['data']);
    check('Bounce with null sender', $bounce['from'] === '');
    check('Bounce: 550 5.1.1 to sender', str_contains($bounce['data'], "Final-Recipient: rfc822; weg@$domain") && str_contains($bounce['data'], 'Status: 5.1.1') && $bm->contentType() === 'multipart/report');
} else {
    check('Bounce sent', false);
}
$ev = static fn(string $type): int => (int)$db->value('SELECT COUNT(*) FROM events WHERE type = ?', [$type]);
check('Blocklist hit logged', $ev('blocked') === 1);
check('Inactive alias silently discarded', $ev('discarded') === 1);
check('Forged sender gets no bounce', $ev('rejected') === 1 && str_contains((string)$db->value("SELECT detail FROM events WHERE type = 'rejected'"), 'SPF: fail'));

$imap = new ImapClient($config['imap']);
$imap->connect();
$count = static function (string $f) use ($imap): int {
    return $imap->status($f)['messages'];
};
check('Inbox empty', $count('INBOX') === 0);
check('Archive: 1 forwarded, 4 blocked, 1 other', $count($folders['forwarded']) === 1 && $count($folders['blocked']) === 4 && $count($folders['other']) === 1,
    $count($folders['forwarded']) . '/' . $count($folders['blocked']) . '/' . $count($folders['other']));

// --- the user's reply via the secret address
$contact = (new Contacts($db))->forAlias((int)$shop['id'])[0];
$replyAddr = "shop+{$contact['token']}@$domain";
$reply = "Return-Path: <me@real.example>\r\n"
    . "Received: from mail.real.example (mail.real.example [198.51.100.20]) by mx1.hosting.example (Postfix) with ESMTPS id 7 for <$replyAddr>; Sat, 26 Dec 2026 10:00:00 +0100\r\n"
    . "From: Jane Doe <me@real.example>\r\nTo: Shop <$replyAddr>\r\nCc: someone@else.example\r\nSubject: Re: Sale\r\n"
    . "Message-ID: <reply1@real.example>\r\nIn-Reply-To: <abc123@shop.example>\r\nX-Originating-IP: 10.1.2.3\r\n"
    . "Autocrypt: addr=me@real.example; keydata=xyz\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
    . "Thanks, bought it.\r\n\r\nOn 25 Dec, Shop <$replyAddr> wrote:\r\n> [Catchalias] To shop@$domain from news@shop.example\r\n> [Catchalias] Manage: https://alias.example.at/aliases/1\r\n>\r\n> Hallo Jörg\r\n";
$spoof = str_replace(['198.51.100.20', 'me@real.example>'], ['203.0.113.77', 'me@real.example>'], $reply);
$sendFrom = str_replace([$replyAddr, 'Re: Sale'], ["shop+info=neu.example@$domain", 'Neue Anfrage'], $reply);
$dns['TXT real.example'] = ['v=spf1 ip4:198.51.100.20 -all'];
$spf2 = new Spf(static fn(string $n, string $t): array => $dns["$t $n"] ?? []);
$processor = new Processor($db, $settings, $config, $spf2);
$imap->append('INBOX', $reply);
$imap->append('INBOX', $spoof);
$imap->append('INBOX', $sendFrom);
$imap->logout();
file_put_contents($capture, '');
$stats = $processor->run(['time' => 30]);
$sent = array_map(static fn(string $l): array => json_decode($l, true), file($capture, FILE_IGNORE_NEW_LINES) ?: []);
check('Reply + send sent, forgery not', count($sent) === 2, json_encode(array_column($sent, 'to')));
$r1 = $sent[0] ?? null;
if ($r1) {
    $rm = MimePart::parse($r1['data']);
    check('Reply goes to the original sender', $r1['to'] === ['news@shop.example']);
    check('Reply from alias address', Address::first($rm->header('From'))['email'] === "shop@$domain");
    check('Real address appears nowhere', !str_contains($r1['data'], 'me@real.example') && !str_contains($r1['data'], '10.1.2.3'), $r1['data']);
    check('Cc removed, new Message-ID, In-Reply-To kept', !$rm->hasHeader('Cc') && !str_contains((string)$rm->header('Message-ID'), 'real.example') && $rm->header('In-Reply-To') === '<abc123@shop.example>');
    check('Banner and secret address removed from quote', !str_contains($r1['data'], '[Catchalias]') && !str_contains($r1['data'], $contact['token']));
}
$r2 = $sent[1] ?? null;
check('Sending via alias to a new address', $r2 && $r2['to'] === ['info@neu.example'] && Address::first(MimePart::parse($r2['data'])->header('From'))['email'] === "shop@$domain");
check('Forged reply refused', $ev('reply_denied') === 1);

// --- reprocessing an already handled message
$imap = new ImapClient($config['imap']);
$imap->connect();
$imap->select($folders['forwarded']);
$u = $imap->search('UNDELETED');
$imap->move($u[0], 'INBOX');
$imap->logout();
file_put_contents($capture, '');
$processor->run();
check('Re-queued mail is forwarded again', count(file($capture) ?: []) === 1);

// --- API
section('API (addy.io-compatible)');
$tok = (new \Catchalias\Store\Tokens($db))->create('Test');
$cfgFile = sys_get_temp_dir() . '/catchalias_cfg_' . getmypid() . '.php';
file_put_contents($cfgFile, '<?php return ' . var_export($config, true) . ';');
$port = 18000 + random_int(0, 900);
$docroot = dirname(__DIR__) . '/public';
$srv = proc_open(['php', '-S', "127.0.0.1:$port", '-t', $docroot, $docroot . '/index.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $sp, null, ['CATCHALIAS_CONFIG' => $cfgFile] + getenv());
usleep(400000);
$call = static function (string $method, string $path, ?array $body = null, ?string $token = null) use ($port): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    $h = ['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest', 'Origin: chrome-extension://bitwarden'];
    if ($token) {
        $h[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_HEADER => true]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $resp = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return [$code, json_decode(substr($resp, $hs), true), substr($resp, 0, $hs)];
};
[$c] = $call('POST', '/api/v1/aliases', ['domain' => $domain], 'falsch');
check('Wrong token → 401', $c === 401);
[$c, , $h] = $call('OPTIONS', '/api/v1/aliases');
check('CORS-Preflight', $c === 204 && str_contains($h, 'Access-Control-Allow-Headers: Authorization'));
[$c, $j] = $call('POST', '/api/v1/aliases', ['domain' => $domain, 'description' => 'Website: example.com. Generated by Bitwarden.'], $tok);
check('Bitwarden request → 201 with data.email', $c === 201 && str_ends_with((string)($j['data']['email'] ?? ''), "@$domain"), json_encode($j));
$new = $aliases->findByEmail((string)($j['data']['email'] ?? ''));
check('Alias with description and label "Bitwarden"', $new && $new['description'] === 'Website: example.com. Generated by Bitwarden.' && ($aliases->withLabels([$new])[0]['labels'][0]['name'] ?? '') === 'Bitwarden');
[$c] = $call('DELETE', '/api/v1/active-aliases/' . ($new['id'] ?? 0), null, $tok);
check('Deactivate via API', $c === 204 && $aliases->find((int)$new['id'])['status'] === 'inactive');
[$c, $j] = $call('GET', '/api/v1/aliases?filter[search]=shop', null, $tok);
check('List with search', $c === 200 && ($j['meta']['total'] ?? 0) >= 1);
[$c] = $call('POST', '/api/v1/aliases', ['domain' => 'fremd.example'], $tok);
check('Foreign domain → 422', $c === 422);
[$c, , $h] = $call('GET', '/login');
check('Web interface: setup redirect', $c === 303 && str_contains($h, 'Location: /setup'));


// ------------------------------------------------ addy.io apps (Android, iOS, browser extension)
section('addy.io apps');
// Response shapes are checked against the Codable models of the iOS app (the strictest client):
// every non-optional field must be present with the right JSON type.
$schema = json_decode((string)file_get_contents(__DIR__ . '/addy_app_models.json'), true);
$shape = static function (string $model, mixed $v, string $at = '$') use (&$shape, $schema): array {
    if (!isset($schema[$model])) {
        return [];
    }
    if (!is_array($v) || ($v !== [] && array_is_list($v))) {
        return ["$at: $model must be an object"];
    }
    $err = [];
    foreach ($schema[$model] as $field => $def) {
        $type = $def['type'];
        if (!array_key_exists($field, $v) || $v[$field] === null) {
            if (!$def['optional']) {
                $err[] = "$at.$field missing ($model)";
            }
            continue;
        }
        $x = $v[$field];
        $list = str_starts_with($type, '[');
        $base = trim($type, '[]');
        foreach ($list ? (is_array($x) && array_is_list($x) ? $x : [null]) : [$x] as $i => $item) {
            $p = $list ? "$at.$field[$i]" : "$at.$field";
            $ok = match ($base) {
                'String' => is_string($item),
                'Int', 'Int64' => is_int($item),
                'Bool' => is_bool($item),
                'Double' => is_int($item) || is_float($item),
                default => true,
            };
            if (!$ok || ($list && $item === null)) {
                $err[] = "$p: expected $type";
            } elseif (isset($schema[$base])) {
                array_push($err, ...$shape($base, $item, $p));
            }
        }
    }
    return $err;
};
$page = static function (string $model, ?array $j) use ($shape): array {
    $err = isset($j['data']) && is_array($j['data']) && array_is_list($j['data']) ? [] : ['$.data must be a list'];
    foreach ($j['data'] ?? [] as $i => $item) {
        array_push($err, ...$shape($model, $item, "\$.data[$i]"));
    }
    if (isset($j['meta'])) {
        array_push($err, ...$shape('Meta', $j['meta'], '$.meta'), ...$shape('Links', $j['links'] ?? null, '$.links'));
    }
    return $err;
};
$ua = 'host.stjin.anonaddy (release) / 6.6.4 (376640400)';
$app = static function (string $method, string $path, ?array $body = null, ?string $token = null, array $extra = []) use ($port, $ua): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    $h = ['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest', 'Accept: application/json', "User-Agent: $ua", ...$extra];
    if ($token) {
        $h[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $resp = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($resp, true), $resp];
};
$q = static fn(array $params): string => '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
$fmt = static fn(array $e): string => implode(' | ', array_slice($e, 0, 4));

(new \Catchalias\Auth($db, ''))->createUser('admin', 'correct horse 12');
[$c, $j] = $app('POST', '/api/auth/login', ['username' => 'admin', 'password' => 'wrong', 'device_name' => 'addy.io for Android']);
check('Login with wrong password → 401', $c === 401 && ($j['message'] ?? '') !== '');
[$c, $j] = $app('POST', '/api/auth/login', ['username' => 'admin', 'password' => 'correct horse 12', 'device_name' => 'addy.io for Android', 'expiration' => null]);
check('Login with user name + password → API key', $c === 200 && $shape('Login', $j) === [] && str_starts_with((string)($j['api_key'] ?? ''), 'ca_'), $fmt($shape('Login', $j)));
$key = (string)($j['api_key'] ?? '');

[$c, $j] = $app('GET', '/api/v1/app-version', null, $key);
check('Version check passes the apps\' minimum (1.7.5)', $c === 200 && $shape('Version', $j) === [] && [$j['major'], $j['minor'], $j['patch']] >= [1, 7, 5]);
[$c, $j] = $app('GET', '/api/v1/account-details', null, $key);
check('account-details matches UserResource', $c === 200 && $shape('SingleUserResource', $j) === [], $fmt($shape('SingleUserResource', $j)));
$defaultRecipient = (string)($j['data']['default_recipient_id'] ?? '');
[$c, $j] = $app('GET', "/api/v1/recipients/$defaultRecipient", null, $key);
check('Default recipient loads (app start)', $c === 200 && $shape('SingleRecipient', $j) === [] && ($j['data']['email'] ?? '') === 'me@real.example', $fmt($shape('SingleRecipient', $j)));
[$c, $j] = $app('GET', '/api/v1/api-token-details', null, $key);
check('api-token-details', $c === 200 && $shape('ApiTokenDetails', $j) === [] && $j['name'] === 'addy.io for Android');

// alias list exactly as the Android app and the extension request it
[$c, $j] = $app('GET', '/api/v1/aliases' . $q(['filter' => ['deleted' => 'with'], 'page' => ['size' => 20, 'number' => 1], 'sort' => '-created_at', 'with' => 'labels']), null, $key);
check('Alias list (Android parameters)', $c === 200 && $page('Aliases', $j) === [] && $j['meta']['total'] >= 3, $fmt($page('Aliases', $j)));
[$c, $j] = $app('GET', '/api/v1/aliases?filter%5Bdeleted%5D=&filter%5Bactive%5D=&filter%5Bpinned%5D=&filter%5Bsearch%5D=&sort=-created_at&page%5Bnumber%5D=1&page%5Bsize%5D=10&with=labels', null, $key, ['X-Requested-From: browser-extension']);
check('Alias list (extension parameters, empty filters)', $c === 200 && $page('Aliases', $j) === [] && array_key_exists('next', $j['links'] ?? []));
[$c, $j] = $app('GET', '/api/v1/aliases' . $q(['filter' => ['deleted' => 'only']]), null, $key);
check('filter[deleted]=only', $c === 200 && $j['data'] !== [] && array_filter($j['data'], static fn($a) => $a['deleted_at'] === null) === []);

[$c, $j] = $app('POST', '/api/v1/aliases', ['domain' => $domain, 'description' => 'From the app', 'format' => 'random_words', 'recipient_ids' => [$defaultRecipient], 'label_ids' => []], $key);
check('Create alias from the app → 201', $c === 201 && $shape('SingleAlias', $j) === [] && ($j['data']['recipients'][0]['id'] ?? '') === $defaultRecipient, $fmt($shape('SingleAlias', $j)));
$a1 = (string)($j['data']['id'] ?? '');
check('App alias: origin "app", no Bitwarden label', ($aliases->find((int)$a1)['created_via'] ?? '') === 'app' && ($j['data']['labels'] ?? null) === []);
[$c, $j] = $app('POST', '/api/v1/aliases', ['domain' => $domain, 'format' => 'custom', 'local_part' => 'newsletter+promo'], $key);
check('Custom alias (extension part dropped)', $c === 201 && ($j['data']['email'] ?? '') === "newsletter@$domain");
$a2 = (string)($j['data']['id'] ?? '');
[$c, $j] = $app('POST', '/api/v1/aliases', ['domain' => $domain, 'format' => 'custom', 'local_part' => 'newsletter'], $key);
check('Duplicate custom alias → 422 with errors', $c === 422 && isset($j['errors']['local_part']));

[$c, $j] = $app('POST', '/api/v1/pinned-aliases', ['id' => $a2], $key);
check('Pin alias', $c === 200 && ($j['data']['pinned'] ?? false) === true);
[$c, $j] = $app('GET', '/api/v1/aliases' . $q(['sort' => 'email']), null, $key);
check('Pinned aliases come first', $c === 200 && ($j['data'][0]['id'] ?? '') === $a2);
[$c, $j] = $app('PATCH', "/api/v1/aliases/$a1", ['description' => 'Changed', 'from_name' => 'Jane'], $key);
check('Edit description and sender name', $c === 200 && $j['data']['description'] === 'Changed' && $j['data']['from_name'] === 'Jane');

[$c, $j] = $app('POST', '/api/v1/labels', ['name' => 'Shopping', 'colour' => '#06b6d4'], $key);
check('Create label', $c === 201 && $shape('SingleLabel', $j) === [] && $j['data']['colour'] === '#06b6d4');
$l1 = (string)($j['data']['id'] ?? '');
[$c, $j] = $app('POST', '/api/v1/alias-labels', ['alias_id' => $a1, 'label_ids' => [$l1]], $key);
check('Assign label to alias', $c === 200 && ($j['data']['labels'][0]['name'] ?? '') === 'Shopping');
[$c, $j] = $app('GET', '/api/v1/labels', null, $key);
$shopping = array_values(array_filter($j['data'] ?? [], static fn($l) => $l['name'] === 'Shopping'))[0] ?? [];
check('Label list with alias count', $c === 200 && ($shopping['aliases_count'] ?? 0) === 1);
[$c, $j] = $app('GET', '/api/v1/aliases' . $q(['filter' => ['label' => $l1]]), null, $key);
check('Filter aliases by label', $c === 200 && count($j['data']) === 1 && $j['data'][0]['id'] === $a1);

[$c, $j] = $app('POST', '/api/v1/aliases/deactivate/bulk', ['ids' => [$a1, $a2]], $key);
check('Bulk deactivate', $c === 200 && count($j['ids'] ?? []) === 2 && str_contains((string)$j['message'], '2 aliases'));
[$c, $j] = $app('POST', '/api/v1/aliases/get/bulk', ['ids' => [$a1, $a2]], $key);
check('Bulk get', $c === 200 && count($j['data']) === 2 && $j['data'][0]['active'] === false);
[$c] = $app('POST', '/api/v1/active-aliases', ['id' => $a1], $key);
check('Activate', $c === 200 && $aliases->find((int)$a1)['status'] === 'active');
[$c] = $app('DELETE', "/api/v1/aliases/$a1", null, $key);
[$c2, $j] = $app('POST', '/api/v1/active-aliases', ['id' => $a1], $key);
check('Delete → 204, activating a deleted alias → 422', $c === 204 && $c2 === 422);
[$c, $j] = $app('PATCH', "/api/v1/aliases/$a1/restore", null, $key);
check('Restore', $c === 200 && $j['data']['active'] === true && $j['data']['deleted_at'] === null);
[$c] = $app('DELETE', "/api/v1/aliases/$a2/forget", null, $key);
[$c2] = $app('GET', "/api/v1/aliases/$a2", null, $key);
check('Forget → 204, then 404', $c === 204 && $c2 === 404);

[$c, $j] = $app('POST', '/api/v1/recipients', ['email' => 'second@real.example'], $key);
check('Add recipient', $c === 201 && $shape('SingleRecipient', $j) === [] && $j['data']['email_verified_at'] !== null);
$r2 = (string)($j['data']['id'] ?? '');
[$c] = $app('DELETE', "/api/v1/active-recipients/$r2", null, $key);
check('Pause recipient', $c === 204 && (int)$db->value('SELECT active FROM recipients WHERE id = ?', [(int)$r2]) === 0);
$aliases->setRecipients((int)$a1, [(int)$r2]);
check('Paused recipient gets no mail', (new \Catchalias\Store\Recipients($db))->forAlias((int)$a1) === []);
[$c] = $app('POST', '/api/v1/active-recipients', ['id' => $r2], $key);
check('Resume recipient', $c === 200 && (new \Catchalias\Store\Recipients($db))->forAlias((int)$a1) === ['second@real.example']);
[$c] = $app('DELETE', "/api/v1/allowed-recipients/$r2", null, $key);
check('Forbid replying from a recipient', $c === 204 && !(new \Catchalias\Store\Recipients($db))->isRecipient('second@real.example'));
[$c] = $app('DELETE', "/api/v1/recipients/$defaultRecipient", null, $key);
check('Default recipient cannot be deleted → 403', $c === 403);
[$c, $j] = $app('POST', '/api/v1/encrypted-recipients', ['id' => $r2], $key);
check('Encryption → 422 with message', $c === 422 && str_contains((string)$j['message'], 'not supported'));
[$c, $j] = $app('GET', '/api/v1/recipients' . $q(['filter' => ['verified' => 'true']]), null, $key);
check('Recipient list', $c === 200 && count($j['data']) === 2 && $page('Recipients', $j) === [], $fmt($page('Recipients', $j)));

[$c, $j] = $app('GET', '/api/v1/domain-options', null, $key);
check('domain-options (incl. sharedDomains)', $c === 200 && $shape('DomainOptions', $j) === [], $fmt($shape('DomainOptions', $j)));
[$c, $j] = $app('GET', '/api/v1/domains', null, $key);
check('Domain list', $c === 200 && $page('Domains', $j) === [] && $j['data'][0]['domain'] === $domain, $fmt($page('Domains', $j)));
$d1 = (string)($j['data'][0]['id'] ?? '');
[$c] = $app('DELETE', "/api/v1/catch-all-domains/$d1", null, $key);
check('Turn catch-all off from the app', $c === 204 && (new \Catchalias\Settings($db))->get('catchall_enabled') === '0');
[$c, $j] = $app('POST', '/api/v1/catch-all-domains', ['id' => $d1], $key);
check('… and on again', $c === 200 && $j['data']['catch_all'] === true);
[$c, $j] = $app('GET', '/api/v1/aliases' . $q(['domain' => $d1, 'page' => ['size' => 1]]), null, $key);
check('Filter aliases by domain, pagination links', $c === 200 && count($j['data']) === 1 && $j['meta']['last_page'] > 1 && str_contains((string)$j['links']['next'], 'page%5Bnumber%5D=2'));

[$c, $j] = $app('POST', '/api/v1/blocklist', ['type' => 'domain', 'value' => 'spam.example'], $key);
check('Add blocklist entry', $c === 201 && $shape('SingleBlocklistEntry', $j) === [], $fmt($shape('SingleBlocklistEntry', $j)));
[$c, $j] = $app('POST', '/api/v1/blocklist/store/bulk', ['type' => 'email', 'values' => ['a@x.example', 'b@x.example']], $key);
check('Bulk add to blocklist', $c === 201 && count($j['data']) === 2);
[$c, $j] = $app('GET', '/api/v1/blocklist' . $q(['filter' => ['type' => 'email'], 'page' => ['number' => 1, 'size' => 20]]), null, $key);
check('Blocklist list', $c === 200 && $page('BlocklistEntries', $j) === [] && $j['meta']['total'] === 2, $fmt($page('BlocklistEntries', $j)));
[$c, $j] = $app('POST', '/api/v1/blocklist/delete/bulk', ['ids' => array_column($j['data'] ?? [], 'id')], $key);
check('Bulk remove from blocklist', $c === 200 && count($j['ids']) === 2);

(new \Catchalias\Store\Events($db))->log('failed', (int)$a1, 'news@shop.example', 'me@real.example', 'Hi', '550 5.1.1 User unknown');
[$c, $j] = $app('GET', '/api/v1/failed-deliveries', null, $key);
check('Failed deliveries from the log', $c === 200 && $page('FailedDeliveries', $j) === [] && ($j['data'][0]['status'] ?? '') === '5.1.1', $fmt($page('FailedDeliveries', $j)));
[$c] = $app('DELETE', '/api/v1/failed-deliveries/' . ($j['data'][0]['id'] ?? 0), null, $key);
check('Delete failed delivery', $c === 204);
[$c1, $j1] = $app('GET', '/api/v1/usernames', null, $key);
[$c2, $j2] = $app('GET', '/api/v1/rules', null, $key);
check('Usernames and rules: empty lists', $c1 === 200 && $j1 === ['data' => []] && $c2 === 200 && $j2 === ['data' => []]);
[$c] = $app('GET', '/api/v1/nonexistent', null, $key);
[$c2] = $app('PUT', '/api/v1/aliases', null, $key);
check('Unknown route → 404, wrong method → 405', $c === 404 && $c2 === 405);

// two-factor login (as the apps and the extension do it)
$secret = \Catchalias\Totp::generateSecret();
$db->run("UPDATE users SET totp_secret = ? WHERE username = 'admin'", [$secret]);
[$c, $j] = $app('POST', '/api/auth/login', ['username' => 'admin', 'password' => 'correct horse 12', 'device_name' => 'addy.io for iOS', 'expiration' => 'month']);
check('Login with 2FA → 422 with mfa_key', $c === 422 && $shape('LoginMfaRequired', $j) === []);
$mfaKey = (string)($j['mfa_key'] ?? '');
[$c] = $app('POST', '/api/auth/mfa', ['mfa_key' => $mfaKey, 'otp' => '000000', 'device_name' => 'addy.io for iOS']);
[$c2] = $app('POST', '/api/auth/mfa', ['mfa_key' => $mfaKey . 'x', 'otp' => \Catchalias\Totp::code($secret), 'device_name' => 'addy.io for iOS']);
check('Wrong code / tampered mfa_key → 401', $c === 401 && $c2 === 401);
[$c, $j] = $app('POST', '/api/auth/mfa', ['mfa_key' => $mfaKey, 'otp' => \Catchalias\Totp::code($secret), 'device_name' => 'addy.io for iOS', 'expiration' => 'month']);
check('Correct code → API key with expiry', $c === 200 && $shape('Login', $j) === [] && $j['expires_at'] !== null);
$key2 = (string)($j['api_key'] ?? '');
[$c] = $app('POST', '/api/auth/logout', null, $key2);
[$c2] = $app('GET', '/api/v1/account-details', null, $key2);
check('Logout deletes the token', $c === 204 && $c2 === 401);
$expired = (new \Catchalias\Store\Tokens($db))->create('old', time() - 10);
[$c] = $app('GET', '/api/v1/account-details', null, $expired);
check('Expired token → 401', $c === 401);

proc_terminate($srv);
proc_terminate($proc);
@unlink($dbFile);
@unlink($capture);
@unlink($cfgFile);

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
