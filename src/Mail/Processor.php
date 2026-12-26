<?php
declare(strict_types=1);

namespace Catchalias\Mail;

use Catchalias\AliasGenerator;
use Catchalias\Database;
use Catchalias\Settings;
use Catchalias\Store\Aliases;
use Catchalias\Store\Blocklist;
use Catchalias\Store\Contacts;
use Catchalias\Store\Events;
use Catchalias\Store\Recipients;
use Catchalias\Util;

/**
 * Fetches mails from the catch-all mailbox and processes them:
 * forward, block, refuse (bounce), reply/send via alias.
 */
final class Processor
{
    /** IMAP archive folder names (fixed, independent of the UI language). */
    public const FOLDERS = [
        'forwarded' => 'Forwarded',
        'blocked' => 'Blocked',
        'replies' => 'Replies',
        'bounces' => 'Bounces',
        'spam' => 'Spam',
        'errors' => 'Errors',
        'other' => 'Other',
    ];
    private const PRIORITY = ['forwarded', 'replies', 'spam', 'blocked', 'bounces', 'errors', 'other'];
    private const MAX_ATTEMPTS = 30;

    private Aliases $aliases;
    private Recipients $recipients;
    private Contacts $contacts;
    private Blocklist $blocklist;
    private Events $events;
    private Spf $spf;
    private ?SmtpClient $smtp = null;
    /** @var (callable(string,string[],string):void)|null */
    private $transport;
    /** @var string[] */
    private array $domains;
    private string $catchall;
    private string $instance;

    public function __construct(private Database $db, private Settings $settings, private array $config, ?Spf $spf = null, ?callable $transport = null)
    {
        $this->aliases = new Aliases($db);
        $this->recipients = new Recipients($db);
        $this->contacts = new Contacts($db);
        $this->blocklist = new Blocklist($db);
        $this->events = new Events($db);
        $this->spf = $spf ?? new Spf();
        $this->transport = $transport;
        $this->domains = array_values(array_map('strtolower', (array)($config['domains'] ?? [])));
        $this->catchall = strtolower((string)($config['mail']['catchall_address'] ?? $config['imap']['username'] ?? ''));
        $this->instance = $settings->instanceId();
    }

    // ================================================================ cron run

    /**
     * @param array{limit?:int,time?:int,log?:callable} $opts
     * @return array<string,mixed>
     */
    public function run(array $opts = []): array
    {
        $limit = (int)($opts['limit'] ?? 100);
        $budget = (int)($opts['time'] ?? 50);
        $log = $opts['log'] ?? static function (string $s): void {
        };
        $started = microtime(true);
        $stats = ['status' => 'ok', 'processed' => 0, 'errors' => 0, 'retry' => 0, 'pending' => 0, 'actions' => [], 'message' => ''];

        $lockFile = CATCHALIAS_ROOT . '/data/process.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['status' => 'locked', 'message' => t('Already running.')] + $stats;
        }
        $imap = new ImapClient((array)$this->config['imap']);
        try {
            $imap->connect();
            $folders = $this->ensureFolders($imap);
            $inbox = (string)($this->config['imap']['inbox'] ?? 'INBOX');
            $info = $imap->select($inbox);
            $uids = $imap->search('UNDELETED');
            $stats['pending'] = count($uids);
            foreach (array_slice($uids, 0, $limit) as $uid) {
                if (microtime(true) - $started > $budget) {
                    $log('Time budget reached, the rest follows in the next run.');
                    break;
                }
                $key = hash('sha256', $info['uidvalidity'] . ':' . $uid . ':' . $inbox);
                $state = $this->db->one('SELECT * FROM message_state WHERE msg_key = ?', [$key]);
                if ($state !== null && (int)$state['done'] === 1) {
                    $this->file($imap, $uid, (string)$state['result'], $folders);
                    continue;
                }
                $msg = $imap->fetchMessage($uid);
                if ($msg === null) {
                    continue;
                }
                $folder = 'errors';
                try {
                    $result = $this->handle($msg['raw']);
                    $folder = $result['folder'];
                    $stats['actions'][$result['action']] = ($stats['actions'][$result['action']] ?? 0) + 1;
                    $log("UID $uid: {$result['action']}");
                } catch (MailException $e) {
                    $attempts = $this->attempt($key, $state);
                    if ($e->temporary && $attempts < self::MAX_ATTEMPTS) {
                        $stats['retry']++;
                        $log("UID $uid: temporary error ({$e->getMessage()}), retrying later");
                        if ($attempts === 1 || $attempts % 10 === 0) {
                            $this->events->log('warning', null, null, null, null, t('Temporary error (attempt {n}): {error}', ['n' => $attempts, 'error' => $e->getMessage()]));
                        }
                        continue;
                    }
                    $stats['errors']++;
                    $this->events->log('error', null, null, null, null, t('Processing failed: {error}', ['error' => $e->getMessage()]));
                    $log("UID $uid: error {$e->getMessage()}");
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    $this->events->log('error', null, null, null, null, t('Internal error: {error}', ['error' => $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()]));
                    $log("UID $uid: internal error {$e->getMessage()}");
                }
                $this->markDone($key, $folder);
                $this->file($imap, $uid, $folder, $folders);
                $stats['processed']++;
            }
            $this->maintenance($imap, $folders);
        } catch (MailException $e) {
            $stats['status'] = 'error';
            $stats['message'] = $e->getMessage();
            $this->events->log('error', null, null, null, null, $e->getMessage());
        } finally {
            $this->smtp?->quit();
            $imap->logout();
            $stats['duration'] = round(microtime(true) - $started, 2);
            $stats['time'] = time();
            $this->settings->set('last_run', (string)json_encode($stats));
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $stats;
    }

    /** @return array<string,string> folder key → IMAP path */
    public function ensureFolders(ImapClient $imap): array
    {
        $root = (string)($this->config['imap']['folder_root'] ?? 'Catchalias');
        $imap->ensureFolder($imap->folderPath($root));
        $out = [];
        foreach (self::FOLDERS as $key => $name) {
            $path = $imap->folderPath($root, $name);
            $imap->ensureFolder($path);
            $out[$key] = $path;
        }
        return $out;
    }

    private function file(ImapClient $imap, int $uid, string $folder, array $folders): void
    {
        $folder = isset($folders[$folder]) ? $folder : 'errors';
        if (!$this->settings->bool('keep_copies') && in_array($folder, ['forwarded', 'replies', 'blocked'], true)) {
            $imap->delete($uid);
            return;
        }
        $imap->move($uid, $folders[$folder]);
    }

    private function attempt(string $key, ?array $state): int
    {
        $now = Util::now();
        if ($state === null) {
            $this->db->insert('message_state', ['msg_key' => $key, 'attempts' => 1, 'done' => 0, 'created_at' => $now, 'updated_at' => $now]);
            return 1;
        }
        $n = (int)$state['attempts'] + 1;
        $this->db->update('message_state', ['attempts' => $n, 'updated_at' => $now], 'msg_key = ?', [$key]);
        return $n;
    }

    private function markDone(string $key, string $folder): void
    {
        $now = Util::now();
        if ($this->db->update('message_state', ['done' => 1, 'result' => $folder, 'updated_at' => $now], 'msg_key = ?', [$key]) === 0) {
            try {
                $this->db->insert('message_state', ['msg_key' => $key, 'attempts' => 0, 'done' => 1, 'result' => $folder, 'created_at' => $now, 'updated_at' => $now]);
            } catch (\PDOException $e) {
                if (!Database::isDuplicate($e)) {
                    throw $e;
                }
            }
        }
    }

    /** Housekeeping: old archive mails, old logs (at most every 6 hours). */
    private function maintenance(ImapClient $imap, array $folders): void
    {
        $last = (int)$this->settings->get('last_maintenance');
        if (time() - $last < 6 * 3600) {
            return;
        }
        $this->settings->set('last_maintenance', (string)time());
        $days = max(1, $this->settings->int('retention_days'));
        $before = date('d-M-Y', time() - $days * 86400);
        foreach ($folders as $key => $path) {
            if ($key === 'other') {
                continue; // never auto-delete mails addressed directly to the mailbox
            }
            try {
                $imap->select($path);
                $old = $imap->search('BEFORE ' . $before);
                if ($old !== []) {
                    $imap->deleteMany($old);
                }
            } catch (MailException) {
            }
        }
        $now = Util::now();
        $this->db->run('DELETE FROM message_state WHERE updated_at < ?', [$now - 60 * 86400]);
        $this->db->run('DELETE FROM login_attempts WHERE created_at < ?', [$now - 86400]);
        $this->events->prune(365);
    }

    // ============================================================ single mail

    /** @return array{folder:string,action:string} */
    public function handle(string $raw): array
    {
        $m = MimePart::parse($raw);
        $from = Address::first($m->header('From'));
        $ctx = [
            'raw' => $m->toString(),
            'fromEmail' => $from['email'] ?? '',
            'fromName' => $from['name'] ?? '',
            'envFrom' => Inspector::envelopeSender($m),
            'subject' => Util::truncate($m->decodedHeader('Subject'), 250),
            'auth' => null,
        ];

        foreach ($m->headerAll('X-Catchalias-Loop') as $v) {
            if (trim($v) === $this->instance) {
                $this->events->log('error', null, $ctx['fromEmail'], null, $ctx['subject'], t('Mail loop detected – message not forwarded.'));
                return ['folder' => 'errors', 'action' => 'loop'];
            }
        }

        $targets = Inspector::targets($m, $this->domains, [$this->catchall]);

        if (Inspector::isBounce($m)) {
            return $this->handleDsn($m, $targets, $ctx);
        }
        if ($targets === []) {
            return ['folder' => 'other', 'action' => 'other'];
        }

        $results = [];
        foreach (array_slice($targets, 0, 10) as $target) {
            $results[] = $this->handleTarget(MimePart::parse($ctx['raw']), $target, $ctx);
        }
        usort($results, static fn(array $a, array $b): int => array_search($a['folder'], self::PRIORITY, true) <=> array_search($b['folder'], self::PRIORITY, true));
        return $results[0];
    }

    /** @return array{folder:string,action:string} */
    private function handleTarget(MimePart $m, string $target, array &$ctx): array
    {
        $local = Address::local($target);
        $domain = Address::domain($target);
        $base = $local;
        $ext = null;
        if (($p = strpos($local, '+')) !== false) {
            $base = substr($local, 0, $p);
            $ext = substr($local, $p + 1);
        }
        $aliasEmail = $base . '@' . $domain;
        $fromEmail = $ctx['fromEmail'];

        // --- replies (alias+TOKEN@) and sending (alias+target=domain.tld@) via an alias
        if ($ext !== null && $ext !== '' && $this->settings->bool('replies_enabled')) {
            $fromRecipient = $fromEmail !== '' && $this->recipients->isRecipient($fromEmail);
            if (preg_match('/^[a-z0-9]{20}$/', $ext)) {
                $contact = $this->contacts->findByToken($ext);
                $alias = $contact ? $this->aliases->find((int)$contact['alias_id']) : null;
                if ($contact && $alias && $alias['email'] === $aliasEmail) {
                    if ($fromRecipient) {
                        return $this->reply($m, $alias, $contact, $ctx, 'replied');
                    }
                    $this->events->log('reply_denied', (int)$alias['id'], $fromEmail, $target, $ctx['subject'],
                        t('Sender is not a registered recipient – forwarded as a normal mail.'));
                }
            } elseif (str_contains($ext, '=') && $fromRecipient) {
                $pos = strrpos($ext, '=');
                $to = Address::normalize(substr($ext, 0, $pos) . '@' . substr($ext, $pos + 1));
                if (Address::isValid($to) && !in_array(Address::domain($to), $this->domains, true)) {
                    $alias = $this->aliases->findByEmail($aliasEmail) ?? $this->autoCreate($base, $domain);
                    if ($alias !== null && $alias['status'] !== 'deleted') {
                        $contact = $this->contacts->ensure((int)$alias['id'], $to);
                        return $this->reply($m, $alias, $contact, $ctx, 'sent');
                    }
                }
            }
        }

        // --- blocklist (before auto-creation so spam does not create aliases)
        $alias = $this->aliases->findByEmail($aliasEmail);
        $block = $this->blocklist->match(array_filter([$fromEmail, $ctx['envFrom']]));
        if ($block !== null) {
            if ($alias) {
                $this->aliases->count('blocked', (int)$alias['id']);
            }
            $this->events->log('blocked', $alias ? (int)$alias['id'] : null, $fromEmail, $aliasEmail, $ctx['subject'], 'Blocklist: ' . $block['value']);
            return ['folder' => 'blocked', 'action' => 'blocked'];
        }

        if ($alias === null) {
            $alias = $this->autoCreate($base, $domain);
            if ($alias === null) {
                return $this->refuse('unknown', $m, $aliasEmail, null, $ctx);
            }
            $this->events->log('created', (int)$alias['id'], $fromEmail, $aliasEmail, $ctx['subject'], t('Created automatically (catch-all)'));
        }
        if ($alias['status'] === 'deleted') {
            return $this->refuse('deleted', $m, $aliasEmail, $alias, $ctx);
        }
        if ($alias['status'] === 'inactive') {
            return $this->refuse('inactive', $m, $aliasEmail, $alias, $ctx);
        }

        $tagSpam = false;
        if (Inspector::isSpam($m)) {
            $action = $this->settings->get('spam_action');
            if ($action === 'hold') {
                $this->events->log('spam', (int)$alias['id'], $fromEmail, $aliasEmail, $ctx['subject'], t('Flagged by the spam filter, kept in the Spam folder.'));
                return ['folder' => 'spam', 'action' => 'spam'];
            }
            $tagSpam = $action === 'tag';
        }
        return $this->forward($m, $alias, $ctx, $tagSpam);
    }

    private function autoCreate(string $local, string $domain): ?array
    {
        if (!$this->settings->bool('catchall_enabled')) {
            return null;
        }
        if (!preg_match('/^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/', $local)
            || in_array($local, AliasGenerator::RESERVED, true)
            || $local . '@' . $domain === $this->catchall) {
            return null;
        }
        $regex = trim($this->settings->get('catchall_regex'));
        if ($regex !== '') {
            $ok = @preg_match('/' . str_replace('/', '\/', $regex) . '/i', $local);
            if ($ok !== 1) {
                return null;
            }
        }
        try {
            return $this->aliases->create($local, $domain, ['created_via' => 'catchall']);
        } catch (\PDOException $e) {
            if (Database::isDuplicate($e)) {
                return $this->aliases->findByEmail($local . '@' . $domain);
            }
            throw $e;
        }
    }

    // ============================================================ refusing

    /** @return array{folder:string,action:string} */
    private function refuse(string $kind, MimePart $m, string $aliasEmail, ?array $alias, array &$ctx): array
    {
        $aliasId = $alias ? (int)$alias['id'] : null;
        if ($aliasId !== null) {
            $this->aliases->count('blocked', $aliasId);
        }
        $why = ['unknown' => t('Unknown address'), 'deleted' => t('Alias deleted'), 'inactive' => t('Alias inactive')][$kind];
        if ($this->settings->get($kind . '_action') === 'bounce') {
            [$ok, $reason] = $this->bounce($m, $aliasEmail, $ctx);
            if ($ok) {
                $this->events->log('bounced', $aliasId, $ctx['envFrom'], $aliasEmail, $ctx['subject'], t('{why} – non-delivery report sent.', ['why' => $why]));
                return ['folder' => 'blocked', 'action' => 'bounced'];
            }
            $this->events->log('rejected', $aliasId, $ctx['fromEmail'], $aliasEmail, $ctx['subject'], t('{why} – no bounce: {reason}', ['why' => $why, 'reason' => $reason]));
            return ['folder' => 'blocked', 'action' => 'rejected'];
        }
        $this->events->log('discarded', $aliasId, $ctx['fromEmail'], $aliasEmail, $ctx['subject'], t('{why} – silently discarded.', ['why' => $why]));
        return ['folder' => 'blocked', 'action' => 'discarded'];
    }

    /** @return array{0:bool,1:string} */
    private function bounce(MimePart $m, string $aliasEmail, array &$ctx): array
    {
        $to = $ctx['envFrom'];
        if ($to === '' || !Address::isValid($to)) {
            return [false, t('no (valid) envelope sender')];
        }
        if (Inspector::isAutoSubmitted($m)) {
            return [false, t('automatically generated message')];
        }
        if (in_array(Address::domain($to), $this->domains, true)) {
            return [false, t('sender is on an own alias domain')];
        }
        if ($this->settings->get('bounce_policy') !== 'always') {
            $auth = $this->senderAuth($m, $to, $ctx);
            if ($auth !== 'pass') {
                return [false, t('sender not verified (SPF: {result}) – backscatter protection', ['result' => $auth])];
            }
        }
        $hourAgo = Util::now() - 3600;
        if ($this->events->countSince('bounced', $hourAgo, $aliasEmail, $to) > 0) {
            return [false, t('this sender already got a bounce within the last hour')];
        }
        $max = max(1, $this->settings->int('max_bounces_per_hour'));
        if ($this->events->countSince('bounced', $hourAgo) >= $max) {
            return [false, t('limit of {n} bounces per hour reached', ['n' => $max])];
        }
        $dsn = Bounce::build($to, $aliasEmail, $m, Address::domain($aliasEmail));
        $allowNull = (bool)($this->config['smtp']['allow_null_sender'] ?? true);
        try {
            $this->send($allowNull ? '' : $this->envelopeFrom(), [$to], $dsn);
        } catch (MailException $e) {
            if (!$allowNull || $e->temporary) {
                throw $e;
            }
            $this->send($this->envelopeFrom(), [$to], $dsn); // server does not allow the null sender
        }
        return [true, ''];
    }

    /** Sender verification: trusted Authentication-Results, otherwise our own SPF check. */
    private function senderAuth(MimePart $m, string $sender, array &$ctx): string
    {
        $cacheKey = 'auth:' . $sender;
        if (isset($ctx[$cacheKey])) {
            return $ctx[$cacheKey];
        }
        $ar = Inspector::authResults($m, (string)($this->config['mail']['trusted_authserv_id'] ?? ''));
        if (($ar['dmarc'] ?? '') === 'pass' || ($ar['spf'] ?? '') === 'pass') {
            return $ctx[$cacheKey] = 'pass';
        }
        if (isset($ar['dmarc']) && $ar['dmarc'] === 'fail') {
            return $ctx[$cacheKey] = 'fail';
        }
        $ip = Inspector::clientIp($m, (string)($this->config['mail']['mx_hostname_suffix'] ?? ''));
        if ($ip === null || $sender === '') {
            return $ctx[$cacheKey] = 'none';
        }
        return $ctx[$cacheKey] = $this->spf->check($ip, Address::domain($sender));
    }

    // ========================================================= forwarding

    /** @return array{folder:string,action:string} */
    private function forward(MimePart $m, array $alias, array &$ctx, bool $tagSpam): array
    {
        $aliasId = (int)$alias['id'];
        $targets = $this->recipients->forAlias($aliasId);
        if ($targets === []) {
            $this->events->log('error', $aliasId, $ctx['fromEmail'], $alias['email'], $ctx['subject'], t('No recipient configured – please add a destination address under "Recipients".'));
            return ['folder' => 'errors', 'action' => 'no_recipient'];
        }

        // contact + secret reply address
        $replyTo = Address::first($m->header('Reply-To'));
        $contactEmail = $replyTo['email'] ?? $ctx['fromEmail'];
        $contactName = ($replyTo['name'] ?? '') !== '' ? $replyTo['name'] : $ctx['fromName'];
        $contact = null;
        $replyAddress = $alias['email'];
        if ($contactEmail !== '' && Address::isValid($contactEmail) && !in_array(Address::domain($contactEmail), $this->domains, true)) {
            $contact = $this->contacts->ensure($aliasId, $contactEmail, $ctx['fromName'] !== '' ? $ctx['fromName'] : $contactName);
            if ($this->settings->bool('replies_enabled')) {
                $replyAddress = $alias['local_part'] . '+' . $contact['token'] . '@' . $alias['domain'];
            }
        }

        // spoofing check (only for the warning) – still needs the Received headers
        $warning = null;
        $auth = null;
        if ($this->settings->bool('spoof_warning')) {
            $auth = $this->senderAuth($m, $ctx['envFrom'] !== '' ? $ctx['envFrom'] : $ctx['fromEmail'], $ctx);
            if ($auth === 'fail') {
                $warning = t('The sender could not be verified (SPF/DMARC failed) – possibly forged.');
            }
        }

        // rewrite headers
        $origCc = $m->header('Cc');
        $origFrom = $m->header('From');
        $m->removeHeader('Received', 'Return-Path', 'Delivered-To', 'X-Original-To', 'Envelope-To', 'X-Envelope-To', 'X-Delivered-To',
            'X-Rcpt-To', 'DKIM-Signature', 'ARC-*', 'Authentication-Results', 'Received-SPF', 'Sender', 'Reply-To', 'From', 'Bcc',
            'X-Catchalias-*', 'X-Google-DKIM-Signature');
        if ($auth !== null) {
            $m->addHeader('X-Catchalias-Authentication', 'spf=' . $auth . '; sender=' . ($ctx['envFrom'] ?: '<>'));
        }
        if ($this->settings->bool('strip_read_receipts')) {
            $m->removeHeader('Disposition-Notification-To', 'Return-Receipt-To', 'X-Confirm-Reading-To');
        }
        if ($this->settings->bool('hide_cc')) {
            $m->renameHeader('To', 'X-Catchalias-Original-To');
            $m->renameHeader('Cc', 'X-Catchalias-Original-Cc');
            $m->setHeader('To', $alias['email']);
        }
        $senderLabel = str_replace('@', ' at ', $ctx['fromEmail'] !== '' ? $ctx['fromEmail'] : 'unbekannt');
        $display = $ctx['fromName'] !== '' ? $ctx['fromName'] . ' (' . $senderLabel . ')' : $senderLabel;
        $m->setHeader('From', Header::formatAddress($display, $replyAddress));
        $m->setHeader('Reply-To', Header::formatAddress($ctx['fromName'] !== '' ? $ctx['fromName'] : $contactName, $replyAddress));
        if ($origFrom !== null) {
            $m->addHeader('X-Catchalias-Original-From', self::ascii($origFrom));
        }
        $m->addHeader('X-Catchalias-Original-Sender', $ctx['envFrom'] !== '' ? $ctx['envFrom'] : '<>');
        $m->addHeader('X-Catchalias-Alias', $alias['email']);
        $m->addHeader('X-Catchalias-Loop', $this->instance);
        if (!$m->hasHeader('Message-ID')) {
            $m->setHeader('Message-ID', '<' . Util::token(12) . '@' . $alias['domain'] . '>');
        }
        if (!$m->hasHeader('Date')) {
            $m->setHeader('Date', date('r'));
        }
        if (!$m->hasHeader('MIME-Version')) {
            $m->setHeader('MIME-Version', '1.0');
        }
        if ($tagSpam) {
            $m->setHeader('Subject', Header::encodeText('[SPAM] ' . $m->decodedHeader('Subject')));
        }
        if ($this->settings->bool('rewrite_unsubscribe')) {
            $this->rewriteUnsubscribe($m, $alias);
        }

        // content: remove trackers, insert banner
        $trackers = 0;
        $hosts = [];
        if (!$m->isProtected()) {
            $firstHtml = null;
            $firstText = null;
            foreach ($m->textParts() as $part) {
                if ($part->contentType() === 'text/html') {
                    if ($this->settings->bool('block_trackers')) {
                        $r = TrackerBlocker::clean($part->text());
                        if ($r['count'] > 0) {
                            $part->setText($r['html']);
                            $trackers += $r['count'];
                            $hosts = array_values(array_unique([...$hosts, ...$r['hosts']]));
                        }
                    }
                    $firstHtml ??= $part;
                } elseif ($firstText === null) {
                    $firstText = $part;
                }
            }
            $position = $this->settings->get('banner_position');
            if ($position !== 'off' || $warning !== null) {
                $position = $position === 'off' ? 'top' : $position;
                $base = rtrim((string)($this->config['app']['base_url'] ?? ''), '/');
                $info = [
                    'alias' => $alias['email'],
                    'sender' => $ctx['fromEmail'] !== '' ? $ctx['fromEmail'] : 'unbekannt',
                    'manage_url' => $base !== '' ? $base . '/aliases/' . $aliasId : null,
                    'trackers' => $trackers,
                    'tracker_hosts' => $hosts,
                    'warning' => $warning,
                    'cc' => $this->settings->bool('hide_cc') && $origCc !== null
                        ? implode(', ', array_column(Address::parseList($origCc), 'email')) : null,
                ];
                $firstHtml?->setText(Banner::insertHtml($firstHtml->text(), Banner::html($info), $position));
                $firstText?->setText(Banner::insertText($firstText->text(), Banner::text($info), $position));
            }
        }

        try {
            $this->send($this->envelopeFrom(), $targets, $m->toString());
        } catch (MailException $e) {
            if ($e->getCode() !== 1) {
                if (!$e->temporary) {
                    $this->events->log('failed', $aliasId, $ctx['fromEmail'], implode(', ', $targets), $ctx['subject'], $e->getMessage());
                }
                throw $e;
            }
            $this->events->log('warning', $aliasId, $ctx['fromEmail'], implode(', ', $targets), $ctx['subject'], $e->getMessage());
        }
        $this->aliases->count('forwarded', $aliasId, $trackers);
        if ($contact) {
            $this->contacts->touch((int)$contact['id'], 'received');
        }
        $this->events->log('forwarded', $aliasId, $ctx['fromEmail'], $alias['email'], $ctx['subject'],
            $trackers > 0 ? t('{n} tracking pixel(s) removed ({hosts})', ['n' => $trackers, 'hosts' => implode(', ', $hosts)]) : null);
        return ['folder' => 'forwarded', 'action' => 'forwarded'];
    }

    /** Route mailto: unsubscribe links through the alias so the real address stays hidden. */
    private function rewriteUnsubscribe(MimePart $m, array $alias): void
    {
        $lu = $m->header('List-Unsubscribe');
        if ($lu === null || stripos($lu, 'mailto:') === false) {
            return;
        }
        $new = preg_replace_callback('/<mailto:([^>?]+)(\?[^>]*)?>/i', static function (array $mm) use ($alias): string {
            $target = Address::normalize(rawurldecode($mm[1]));
            if (!Address::isValid($target)) {
                return $mm[0];
            }
            $pos = strrpos($target, '@');
            $via = $alias['local_part'] . '+' . substr($target, 0, $pos) . '=' . substr($target, $pos + 1) . '@' . $alias['domain'];
            return '<mailto:' . $via . ($mm[2] ?? '') . '>';
        }, $lu);
        if (is_string($new)) {
            $m->setHeader('List-Unsubscribe', $new);
        }
    }

    // ============================================== replies / sending via alias

    /** @return array{folder:string,action:string} */
    private function reply(MimePart $m, array $alias, array $contact, array &$ctx, string $kind): array
    {
        $aliasId = (int)$alias['id'];
        $auth = $this->senderAuth($m, $ctx['envFrom'] !== '' ? $ctx['envFrom'] : $ctx['fromEmail'], $ctx);
        if ($auth === 'fail') {
            $this->events->log('reply_denied', $aliasId, $ctx['fromEmail'], $contact['email'], $ctx['subject'], t('SPF/DMARC failed – reply not sent.'));
            return ['folder' => 'blocked', 'action' => 'reply_denied'];
        }
        $m->removeHeader('Received', 'Return-Path', 'Delivered-To', 'X-Original-To', 'Envelope-To', 'X-Envelope-To', 'X-Delivered-To',
            'X-Rcpt-To', 'DKIM-Signature', 'ARC-*', 'Authentication-Results', 'Received-SPF', 'Sender', 'Reply-To', 'From', 'To', 'Cc',
            'Bcc', 'Message-ID', 'X-Originating-IP', 'X-Sender*', 'X-Google-*', 'X-Gm-*', 'X-MS-*', 'X-Microsoft-*', 'X-Apple-*',
            'X-Yahoo-*', 'X-Spam*', 'X-Catchalias-*', 'Autocrypt', 'OpenPGP', 'Disposition-Notification-To', 'Return-Receipt-To',
            'X-Confirm-Reading-To', 'X-Mozilla-*', 'X-Identity-Key', 'X-Account-Key');
        $m->setHeader('From', Header::formatAddress((string)($alias['from_name'] ?? ''), $alias['email']));
        $m->setHeader('To', Header::formatAddress((string)($contact['name'] ?? ''), $contact['email']));
        $m->setHeader('Message-ID', '<' . Util::token(12) . '@' . $alias['domain'] . '>');
        $m->addHeader('X-Catchalias-Loop', $this->instance);
        if (!$m->hasHeader('Date')) {
            $m->setHeader('Date', date('r'));
        }

        // remove banners and secret reply addresses from the content
        if (!$m->isProtected()) {
            $secret = '/' . preg_quote($alias['local_part'], '/') . '\+[a-z0-9]{20}@' . preg_quote($alias['domain'], '/') . '/i';
            foreach ($m->textParts() as $part) {
                $text = $part->text();
                $clean = $part->contentType() === 'text/html' ? Banner::stripHtml($text) : Banner::stripText($text);
                $clean = preg_replace($secret, $alias['email'], $clean) ?? $clean;
                if ($clean !== $text) {
                    $part->setText($clean);
                }
            }
        }

        try {
            $this->send($this->envelopeFrom(), [$contact['email']], $m->toString());
        } catch (MailException $e) {
            if (!$e->temporary) {
                $this->events->log('failed', $aliasId, $alias['email'], $contact['email'], $ctx['subject'], $e->getMessage());
            }
            throw $e;
        }
        $this->aliases->count($kind === 'sent' ? 'sent' : 'replied', $aliasId);
        $this->contacts->touch((int)$contact['id'], 'replied');
        $this->events->log($kind, $aliasId, $alias['email'], $contact['email'], $ctx['subject']);
        return ['folder' => 'replies', 'action' => $kind];
    }

    // ============================================================== Bounces

    /** @return array{folder:string,action:string} */
    private function handleDsn(MimePart $m, array $targets, array $ctx): array
    {
        if ($targets !== []) {
            $this->events->log('dsn', null, $ctx['fromEmail'], implode(', ', $targets), $ctx['subject'],
                t('Non-delivery report sent to an alias – probably spam backscatter, discarded.'));
            return ['folder' => 'bounces', 'action' => 'dsn'];
        }
        $aliasId = null;
        foreach ($m->parts() as $p) {
            $ct = $p->contentType();
            if ($ct === 'text/rfc822-headers' || $ct === 'message/rfc822' || $ct === 'message/rfc822-headers') {
                $orig = MimePart::parse($p->decodedBody(), 1);
                $aliasEmail = $orig->header('X-Catchalias-Alias') ?? Address::first($orig->header('From'))['email'] ?? null;
                $alias = $aliasEmail ? $this->aliases->findByEmail(Address::normalize($aliasEmail)) : null;
                $aliasId = $alias ? (int)$alias['id'] : null;
            }
        }
        $failures = Inspector::dsnFailures($m);
        if ($failures === []) {
            $this->events->log('dsn', $aliasId, $ctx['fromEmail'], null, $ctx['subject'], t('Delivery report received.'));
        }
        foreach ($failures as $f) {
            $this->events->log('failed', $aliasId, $ctx['fromEmail'], $f['recipient'], $ctx['subject'],
                trim($f['status'] . ' ' . $f['diagnostic']));
        }
        return ['folder' => 'bounces', 'action' => 'dsn'];
    }

    // ============================================================== sending

    private function envelopeFrom(): string
    {
        return (string)(($this->config['smtp']['envelope_from'] ?? '') ?: ($this->config['smtp']['username'] ?? ''));
    }

    /** @param string[] $to */
    private function send(string $from, array $to, string $data): void
    {
        if ($this->transport !== null) {
            ($this->transport)($from, $to, $data);
            return;
        }
        $this->smtp ??= new SmtpClient((array)$this->config['smtp']);
        $this->smtp->send($from, $to, $data);
    }

    private static function ascii(string $s): string
    {
        return preg_replace('/[^\x20-\x7e\t]/', '?', $s) ?? $s;
    }
}
