<?php
declare(strict_types=1);

namespace Catchalias\Web;

use Catchalias\AliasGenerator;
use Catchalias\App;
use Catchalias\Auth;
use Catchalias\I18n;
use Catchalias\Mail\Address;
use Catchalias\Mail\ImapClient;
use Catchalias\Mail\Inspector;
use Catchalias\Mail\MailException;
use Catchalias\Mail\MimePart;
use Catchalias\Mail\Processor;
use Catchalias\Mail\SmtpClient;
use Catchalias\Settings;
use Catchalias\Store\Aliases;
use Catchalias\Store\Blocklist;
use Catchalias\Store\Contacts;
use Catchalias\Store\Events;
use Catchalias\Store\Labels;
use Catchalias\Store\Recipients;
use Catchalias\Store\Tokens;
use Catchalias\Totp;
use Catchalias\Util;

/** All pages of the web interface. */
final class Controller
{
    private Aliases $aliases;
    private Labels $labels;
    private Recipients $recipients;
    private Events $events;

    public function __construct(private App $app, private Auth $auth, private View $view)
    {
        $db = $app->db();
        $this->aliases = new Aliases($db);
        $this->labels = new Labels($db);
        $this->recipients = new Recipients($db);
        $this->events = new Events($db);
    }

    public function routes(Router $r): void
    {
        $r->get('/login', fn() => $this->login());
        $r->post('/login', fn() => $this->login());
        $r->post('/logout', fn() => $this->logout());
        $r->get('/setup', fn() => $this->setup());
        $r->post('/setup', fn() => $this->setup());
        $r->get('/cron', fn() => $this->cron());

        $r->get('/', fn() => $this->dashboard());
        $r->get('/aliases', fn() => $this->aliasIndex());
        $r->get('/aliases/new', fn() => $this->aliasNew());
        $r->post('/aliases/new', fn() => $this->aliasNew());
        $r->post('/aliases/bulk', fn() => $this->aliasBulk());
        $r->get('/aliases/{id}', fn($id) => $this->aliasShow((int)$id));
        $r->post('/aliases/{id}', fn($id) => $this->aliasShow((int)$id));
        $r->post('/aliases/{id}/status', fn($id) => $this->aliasStatus((int)$id));
        $r->get('/labels', fn() => $this->labelIndex());
        $r->post('/labels', fn() => $this->labelIndex());
        $r->post('/labels/{id}', fn($id) => $this->labelUpdate((int)$id));
        $r->get('/blocklist', fn() => $this->blocklistIndex());
        $r->post('/blocklist', fn() => $this->blocklistIndex());
        $r->post('/blocklist/{id}/delete', fn($id) => $this->blocklistDelete((int)$id));
        $r->get('/recipients', fn() => $this->recipientIndex());
        $r->post('/recipients', fn() => $this->recipientIndex());
        $r->post('/recipients/{id}', fn($id) => $this->recipientAction((int)$id));
        $r->get('/mailbox', fn() => $this->mailbox());
        $r->get('/mailbox/message', fn() => $this->mailboxMessage());
        $r->post('/mailbox/action', fn() => $this->mailboxAction());
        $r->post('/mailbox/run', fn() => $this->mailboxRun());
        $r->post('/mailbox/test', fn() => $this->mailboxTest());
        $r->get('/events', fn() => $this->eventIndex());
        $r->get('/settings', fn() => $this->settings());
        $r->post('/settings', fn() => $this->settings());
        $r->get('/settings/security', fn() => $this->security());
        $r->post('/settings/security', fn() => $this->security());
        $r->get('/settings/tokens', fn() => $this->tokens());
        $r->get('/settings/api', fn() => $this->view->redirect('/settings/tokens'));
        $r->post('/settings/tokens', fn() => $this->tokens());
    }

    // ---------------------------------------------------------------- helpers

    private function requireUser(): array
    {
        if (!$this->auth->hasUsers()) {
            $this->view->redirect('/setup');
        }
        $user = $this->auth->user();
        if ($user === null) {
            $this->view->redirect('/login');
        }
        $this->view->user = $user;
        return $user;
    }

    private function isPost(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    }

    /** POST with a valid CSRF token? Aborts otherwise. */
    private function posted(): bool
    {
        if (!$this->isPost()) {
            return false;
        }
        if (!$this->auth->checkCsrf($_POST['_csrf'] ?? null)) {
            http_response_code(419);
            $this->view->render('error', ['title' => t('Session expired'), 'message' => t('Please reload the page and try again.')], 419, false);
            exit;
        }
        return true;
    }

    private function in(string $key, string $default = ''): string
    {
        $v = $_POST[$key] ?? $_GET[$key] ?? $default;
        return is_string($v) ? trim($v) : $default;
    }

    /** @return int[] */
    private function ints(string $key): array
    {
        $v = $_POST[$key] ?? [];
        return is_array($v) ? array_values(array_filter(array_map('intval', $v))) : [];
    }

    private function back(string $fallback): never
    {
        $ret = $this->in('return');
        if ($ret === '/' || preg_match('#^/[^/\\\\]#', $ret) && !str_contains($ret, '\\')) {
            header('Location: ' . $this->app->basePath() . $ret, true, 303);
            exit;
        }
        $this->view->redirect($fallback);
    }

    // ------------------------------------------------------------ login

    private function login(): void
    {
        if (!$this->auth->hasUsers()) {
            $this->view->redirect('/setup');
        }
        if ($this->auth->user() !== null) {
            $this->view->redirect('/');
        }
        $error = null;
        if ($this->posted()) {
            $error = $this->auth->attempt($this->in('username'), (string)($_POST['password'] ?? ''), $this->in('code'));
            if ($error === null) {
                $this->view->redirect('/');
            }
        }
        $this->view->render('login', ['error' => $error, 'username' => $this->in('username')], $error ? 401 : 200, false);
    }

    private function logout(): void
    {
        if ($this->posted()) {
            $this->auth->logout();
        }
        $this->view->redirect('/login');
    }

    private function setup(): void
    {
        if ($this->auth->hasUsers()) {
            $this->view->redirect('/login');
        }
        $errors = [];
        if ($this->posted()) {
            $token = (string)($this->app->config['app']['setup_token'] ?? '');
            $username = $this->in('username');
            $password = (string)($_POST['password'] ?? '');
            $recipient = $this->in('recipient');
            if (App::isPlaceholder($token) || !hash_equals($token, $this->in('setup_token'))) {
                $errors[] = t('The setup code is wrong (app.setup_token in config/config.php).');
            }
            if (!preg_match('/^[A-Za-z0-9._@-]{3,100}$/', $username)) {
                $errors[] = t('Username: 3–100 characters (letters, digits, . _ - @).');
            }
            if (strlen($password) < 12) {
                $errors[] = t('The password must be at least 12 characters long.');
            }
            if ($password !== (string)($_POST['password2'] ?? '')) {
                $errors[] = t('The passwords do not match.');
            }
            if (!Address::isValid(Address::normalize($recipient))) {
                $errors[] = t('Please enter a valid destination address (your real email address).');
            }
            if ($errors === []) {
                try {
                    $this->recipients->add($recipient, '', $this->app->domains(), true);
                    $this->auth->createUser($username, $password);
                    $this->auth->attempt($username, $password, '');
                    $this->auth->flash('ok', t('Welcome! Now create a token for Bitwarden under Settings → API tokens.'));
                    $this->view->redirect('/');
                } catch (\InvalidArgumentException $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }
        $this->view->render('setup', ['errors' => $errors, 'warnings' => $this->app->configWarnings()], 200, false);
    }

    private function cron(): void
    {
        $token = (string)($this->app->config['app']['cron_token'] ?? '');
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        if (App::isPlaceholder($token) || !hash_equals($token, (string)($_GET['token'] ?? ''))) {
            http_response_code(403);
            echo "forbidden\n";
            return;
        }
        @set_time_limit(120);
        $stats = $this->app->processor()->run(['time' => 45]);
        echo json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
    }

    // ------------------------------------------------------------ dashboard

    private function dashboard(): void
    {
        $this->requireUser();
        $this->view->active = 'dashboard';
        $this->view->render('dashboard', [
            'stats' => $this->aliases->stats(),
            'lastRun' => $this->app->settings()->json('last_run'),
            'recent' => $this->events->recent(12),
            'daily' => $this->events->daily(14),
            'recipientCount' => count($this->recipients->all()),
            'tokenCount' => count((new Tokens($this->app->db()))->all()),
            'warnings' => $this->app->configWarnings(),
        ]);
    }

    // --------------------------------------------------------------- aliases

    private function aliasIndex(): void
    {
        $this->requireUser();
        $this->view->active = 'aliases';
        $f = [
            'q' => $this->in('q'),
            'status' => $this->in('status'),
            'label' => (int)$this->in('label'),
            'domain' => $this->in('domain'),
            'via' => $this->in('via'),
            'sort' => $this->in('sort'),
        ];
        $page = max(1, (int)$this->in('page', '1'));
        $result = $this->aliases->search($f, $page, 50);
        $this->view->render('aliases', [
            'filter' => $f,
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'labels' => $this->labels->all(),
            'domains' => $this->app->domains(),
        ]);
    }

    private function aliasNew(): void
    {
        $this->requireUser();
        $this->view->active = 'aliases';
        $error = null;
        if ($this->posted()) {
            try {
                $format = $this->in('format');
                if (!isset(AliasGenerator::FORMATS[$format])) {
                    $format = 'random_characters';
                }
                $alias = $this->app->generator()->create($this->in('domain'), $format, $this->in('local_part'), [
                    'description' => $this->in('description') !== '' ? Util::truncate($this->in('description'), 1000) : null,
                    'from_name' => $this->in('from_name') !== '' ? Util::truncate($this->in('from_name'), 190) : null,
                    'created_via' => 'manual',
                ]);
                $this->aliases->setLabels((int)$alias['id'], $this->ints('labels'));
                $this->aliases->setRecipients((int)$alias['id'], $this->ints('recipients'));
                $this->events->log('created', (int)$alias['id'], null, $alias['email'], null, t('Created manually'));
                $this->auth->flash('ok', t('Alias {email} was created.', ['email' => $alias['email']]));
                $this->view->redirect('/aliases/' . $alias['id']);
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
        $this->view->render('alias_new', [
            'error' => $error,
            'domains' => $this->app->domains(),
            'defaultDomain' => $this->app->defaultDomain(),
            'defaultFormat' => $this->app->settings()->get('default_alias_format'),
            'labels' => $this->labels->all(),
            'recipients' => $this->recipients->all(),
        ]);
    }

    private function aliasShow(int $id): void
    {
        $this->requireUser();
        $this->view->active = 'aliases';
        $alias = $this->aliases->find($id);
        if ($alias === null) {
            $this->notFound();
        }
        if ($this->posted()) {
            $this->aliases->update($id, [
                'description' => $this->in('description') !== '' ? Util::truncate($this->in('description'), 1000) : null,
                'from_name' => $this->in('from_name') !== '' ? Util::truncate($this->in('from_name'), 190) : null,
            ]);
            $newLabel = $this->in('new_label');
            $labelIds = $this->ints('labels');
            if ($newLabel !== '') {
                $labelIds[] = $this->labels->ensure($newLabel);
            }
            $this->aliases->setLabels($id, $labelIds);
            $this->aliases->setRecipients($id, $this->ints('recipients'));
            $this->auth->flash('ok', t('Saved.'));
            $this->view->redirect('/aliases/' . $id);
        }
        $alias = $this->aliases->withLabels([$alias])[0];
        $this->view->render('alias_show', [
            'alias' => $alias,
            'labels' => $this->labels->all(),
            'labelIds' => $this->aliases->labelIds($id),
            'recipients' => $this->recipients->all(),
            'recipientIds' => $this->aliases->recipientIds($id),
            'effective' => $this->recipients->forAlias($id),
            'contacts' => (new Contacts($this->app->db()))->forAlias($id, 50),
            'events' => $this->events->recent(30, $id),
            'repliesEnabled' => $this->app->settings()->bool('replies_enabled'),
        ]);
    }

    private function aliasStatus(int $id): void
    {
        $this->requireUser();
        $this->posted();
        $alias = $this->aliases->find($id);
        if ($alias === null) {
            $this->notFound();
        }
        $action = $this->in('action');
        switch ($action) {
            case 'activate':
            case 'restore':
                $this->aliases->setStatus($id, 'active');
                $this->auth->flash('ok', t('{email} is active.', ['email' => $alias['email']]));
                break;
            case 'deactivate':
                $this->aliases->setStatus($id, 'inactive');
                $this->auth->flash('ok', t('{email} is deactivated.', ['email' => $alias['email']]));
                break;
            case 'delete':
                $this->aliases->setStatus($id, 'deleted');
                $this->auth->flash('ok', t('{email} was deleted (it can be restored).', ['email' => $alias['email']]));
                break;
            case 'pin':
            case 'unpin':
                $this->aliases->update($id, ['pinned' => $action === 'pin' ? 1 : 0]);
                $this->auth->flash('ok', $action === 'pin' ? t('{email} is pinned.', ['email' => $alias['email']]) : t('{email} is no longer pinned.', ['email' => $alias['email']]));
                break;
            case 'forget':
                $this->aliases->forget($id);
                $this->auth->flash('ok', t('{email} was removed permanently. If mail arrives for it again, catch-all may create it anew.', ['email' => $alias['email']]));
                $this->view->redirect('/aliases');
        }
        $this->back('/aliases/' . $id);
    }

    private function aliasBulk(): void
    {
        $this->requireUser();
        $this->posted();
        $ids = $this->ints('ids');
        $action = $this->in('action');
        $labelId = (int)$this->in('label_id');
        $n = 0;
        foreach ($ids as $id) {
            if ($this->aliases->find($id) === null) {
                continue;
            }
            match ($action) {
                'activate' => $this->aliases->setStatus($id, 'active'),
                'deactivate' => $this->aliases->setStatus($id, 'inactive'),
                'delete' => $this->aliases->setStatus($id, 'deleted'),
                'label_add' => $labelId > 0 ? $this->aliases->addLabel($id, $labelId) : null,
                'label_remove' => $labelId > 0 ? $this->aliases->removeLabel($id, $labelId) : null,
                default => null,
            };
            $n++;
        }
        $this->auth->flash('ok', t('{n} alias(es) updated.', ['n' => $n]));
        $this->back('/aliases');
    }

    // ------------------------------------------------------- labels, blocklist, recipients

    private function labelIndex(): void
    {
        $this->requireUser();
        $this->view->active = 'labels';
        if ($this->posted()) {
            try {
                $this->labels->create($this->in('name'), $this->in('color'));
                $this->auth->flash('ok', t('Label created.'));
            } catch (\Throwable $e) {
                $this->auth->flash('error', $e instanceof \PDOException ? t('A label with this name already exists.') : $e->getMessage());
            }
            $this->view->redirect('/labels');
        }
        $this->view->render('labels', ['labels' => $this->labels->all()]);
    }

    private function labelUpdate(int $id): void
    {
        $this->requireUser();
        $this->posted();
        if ($this->in('action') === 'delete') {
            $this->labels->delete($id);
            $this->auth->flash('ok', t('Label deleted.'));
        } else {
            try {
                $this->labels->update($id, $this->in('name'), $this->in('color'));
                $this->auth->flash('ok', t('Label saved.'));
            } catch (\PDOException) {
                $this->auth->flash('error', t('A label with this name already exists.'));
            }
        }
        $this->view->redirect('/labels');
    }

    private function blocklistIndex(): void
    {
        $this->requireUser();
        $this->view->active = 'blocklist';
        $bl = new Blocklist($this->app->db());
        if ($this->posted()) {
            try {
                $bl->add($this->in('entry'), $this->in('comment'));
                $this->auth->flash('ok', t('Sender blocked: {entry}', ['entry' => $this->in('entry')]));
            } catch (\InvalidArgumentException $e) {
                $this->auth->flash('error', $e->getMessage());
            }
            $this->back('/blocklist');
        }
        $this->view->render('blocklist', ['entries' => $bl->all(), 'prefill' => $this->in('entry')]);
    }

    private function blocklistDelete(int $id): void
    {
        $this->requireUser();
        $this->posted();
        (new Blocklist($this->app->db()))->delete($id);
        $this->auth->flash('ok', t('Entry removed.'));
        $this->view->redirect('/blocklist');
    }

    private function recipientIndex(): void
    {
        $this->requireUser();
        $this->view->active = 'recipients';
        if ($this->posted()) {
            try {
                $this->recipients->add($this->in('email'), $this->in('label'), $this->app->domains(), $this->in('default') === '1');
                $this->auth->flash('ok', t('Recipient added.'));
            } catch (\InvalidArgumentException $e) {
                $this->auth->flash('error', $e->getMessage());
            }
            $this->view->redirect('/recipients');
        }
        $this->view->render('recipients', ['recipients' => $this->recipients->all()]);
    }

    private function recipientAction(int $id): void
    {
        $this->requireUser();
        $this->posted();
        if ($this->in('action') === 'delete') {
            if (count($this->recipients->all()) <= 1) {
                $this->auth->flash('error', t('The last recipient cannot be deleted.'));
            } else {
                $this->recipients->delete($id);
                $this->auth->flash('ok', t('Recipient deleted.'));
            }
        } elseif ($this->in('action') === 'default') {
            $this->recipients->setDefault($id);
            $this->recipients->update($id, ['active' => true]);
            $this->auth->flash('ok', t('Default recipient changed.'));
        } elseif (in_array($this->in('action'), ['activate', 'deactivate', 'allow_reply', 'deny_reply'], true)) {
            $r = $this->recipients->find($id);
            if ($r !== null && $this->in('action') === 'deactivate' && (int)$r['is_default'] === 1) {
                $this->auth->flash('error', t('The default recipient cannot be deactivated.'));
            } elseif ($r !== null) {
                $this->recipients->update($id, match ($this->in('action')) {
                    'activate' => ['active' => true],
                    'deactivate' => ['active' => false],
                    'allow_reply' => ['can_reply_send' => true],
                    default => ['can_reply_send' => false],
                });
                $this->auth->flash('ok', t('Saved.'));
            }
        }
        $this->view->redirect('/recipients');
    }

    // --------------------------------------------------------------- mailbox

    /** @return array{0:ImapClient,1:array<string,string>} */
    private function imap(): array
    {
        $imap = new ImapClient((array)$this->app->config['imap']);
        $imap->connect();
        $folders = ['inbox' => (string)($this->app->config['imap']['inbox'] ?? 'INBOX')]
            + $this->app->processor()->ensureFolders($imap);
        return [$imap, $folders];
    }

    private function mailbox(): void
    {
        $this->requireUser();
        $this->view->active = 'mailbox';
        $key = $this->in('folder', 'inbox');
        $data = ['folder' => $key, 'folders' => [], 'messages' => [], 'error' => null, 'lastRun' => $this->app->settings()->json('last_run')];
        try {
            [$imap, $paths] = $this->imap();
            if (!isset($paths[$key])) {
                $key = 'inbox';
                $data['folder'] = $key;
            }
            foreach ($paths as $k => $path) {
                $data['folders'][$k] = ['path' => $path, 'name' => $k === 'inbox' ? t('Inbox (unprocessed)') : t(Processor::FOLDERS[$k])]
                    + $imap->status($path);
            }
            $imap->select($paths[$key]);
            $uids = array_slice(array_reverse($imap->search('UNDELETED')), 0, 75);
            foreach ($imap->fetchOverview($uids) as $uid => $o) {
                $h = MimePart::parse($o['headers'] . "\r\n");
                $data['messages'][] = [
                    'uid' => $uid,
                    'size' => $o['size'],
                    'date' => $o['date'] !== '' ? (int)strtotime($o['date']) : 0,
                    'from' => $h->decodedHeader('From'),
                    'to' => $h->header('X-Catchalias-Alias')
                        ?? (Address::first($h->header('X-Original-To') ?? $h->header('To'))['email'] ?? $h->decodedHeader('To')),
                    'subject' => $h->decodedHeader('Subject'),
                    'seen' => in_array('\\Seen', $o['flags'], true),
                ];
            }
            usort($data['messages'], static fn(array $a, array $b): int => $b['uid'] <=> $a['uid']);
            $imap->logout();
        } catch (MailException $e) {
            $data['error'] = $e->getMessage();
        }
        $this->view->render('mailbox', $data);
    }

    private function mailboxMessage(): void
    {
        $this->requireUser();
        $this->view->active = 'mailbox';
        $key = $this->in('folder', 'inbox');
        $uid = (int)$this->in('uid');
        try {
            [$imap, $paths] = $this->imap();
            if (!isset($paths[$key])) {
                $this->notFound();
            }
            $imap->select($paths[$key]);
            $msg = $imap->fetchMessage($uid);
            $imap->logout();
        } catch (MailException $e) {
            $this->view->render('error', ['title' => t('Mailbox not reachable'), 'message' => $e->getMessage()], 502);
            return;
        }
        if ($msg === null) {
            $this->notFound();
        }
        $m = MimePart::parse($msg['raw']);
        $preview = '';
        $html = null;
        foreach ($m->textParts() as $p) {
            if ($p->contentType() === 'text/plain' && $preview === '') {
                $preview = $p->text();
            } elseif ($p->contentType() === 'text/html' && $html === null) {
                $html = $p->text();
            }
        }
        if ($preview === '' && $html !== null) {
            $preview = trim(html_entity_decode(strip_tags(preg_replace('#<(style|script)\b.*?</\1>#is', '', $html) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $suffix = (string)($this->app->config['mail']['mx_hostname_suffix'] ?? '');
        $this->view->render('message', [
            'folder' => $key,
            'uid' => $uid,
            'size' => $msg['size'],
            'headers' => $m->headerList(),
            'from' => Address::first($m->header('From')),
            'subject' => $m->decodedHeader('Subject'),
            'preview' => Util::truncate(preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $preview)) ?? '', 20000),
            'diag' => [
                'targets' => Inspector::targets($m, $this->app->domains(), [strtolower((string)($this->app->config['mail']['catchall_address'] ?? ''))]),
                'envelope' => Inspector::envelopeSender($m),
                'client_ip' => Inspector::clientIp($m, $suffix),
                'suffix' => $suffix,
                'auth' => $m->headerAll('Authentication-Results'),
                'spam' => Inspector::isSpam($m),
            ],
        ]);
    }

    private function mailboxAction(): void
    {
        $this->requireUser();
        $this->posted();
        $key = $this->in('folder', 'inbox');
        $uid = (int)$this->in('uid');
        $action = $this->in('action');
        try {
            [$imap, $paths] = $this->imap();
            if (!isset($paths[$key])) {
                $this->notFound();
            }
            $imap->select($paths[$key]);
            if ($action === 'reprocess' && $key !== 'inbox') {
                $imap->move($uid, $paths['inbox']);
                $this->auth->flash('ok', t('Message moved back to the inbox – it will be processed again in the next run.'));
            } elseif ($action === 'delete') {
                $imap->delete($uid);
                $this->auth->flash('ok', t('Message deleted.'));
            } elseif ($action === 'block') {
                $msg = $imap->fetchMessage($uid);
                $from = $msg ? Address::first(MimePart::parse($msg['raw'])->header('From')) : null;
                if ($from) {
                    $entry = $this->in('scope') === 'domain' ? Address::domain($from['email']) : $from['email'];
                    try {
                        (new Blocklist($this->app->db()))->add($entry, t('Blocked from the mailbox'));
                        $this->auth->flash('ok', t('Blocked: {entry}', ['entry' => $entry]));
                    } catch (\InvalidArgumentException $e) {
                        $this->auth->flash('error', $e->getMessage());
                    }
                }
                $imap->logout();
                $this->back('/mailbox');
            }
            $imap->logout();
        } catch (MailException $e) {
            $this->auth->flash('error', $e->getMessage());
        }
        $this->view->redirect('/mailbox', ['folder' => $key]);
    }

    private function mailboxRun(): void
    {
        $this->requireUser();
        $this->posted();
        @set_time_limit(120);
        $s = $this->app->processor()->run(['time' => 40]);
        if ($s['status'] === 'locked') {
            $this->auth->flash('warn', t('Processing is already running (cron job).'));
        } elseif ($s['status'] === 'error') {
            $this->auth->flash('error', t('Error: {error}', ['error' => $s['message']]));
        } else {
            $parts = [];
            foreach ($s['actions'] as $a => $n) {
                $parts[] = "$a: $n";
            }
            $this->auth->flash('ok', t('{n} message(s) processed', ['n' => $s['processed']]) . ($parts ? ' (' . implode(', ', $parts) . ')' : '')
                . ($s['retry'] ? ', ' . t('{n} will be retried later', ['n' => $s['retry']]) : '') . '.');
        }
        $this->back('/mailbox');
    }

    private function mailboxTest(): void
    {
        $this->requireUser();
        $this->posted();
        try {
            [$imap, $paths] = $this->imap();
            $st = $imap->status($paths['inbox']);
            $imap->logout();
            $this->auth->flash('ok', t('IMAP OK – {n} message(s) in the inbox. Folders: {folders}', ['n' => $st['messages'], 'folders' => implode(', ', $paths)]));
        } catch (MailException $e) {
            $this->auth->flash('error', 'IMAP: ' . $e->getMessage());
        }
        $to = $this->in('test_to');
        if ($to !== '') {
            try {
                $smtp = new SmtpClient((array)$this->app->config['smtp']);
                $from = (string)(($this->app->config['smtp']['envelope_from'] ?? '') ?: $this->app->config['smtp']['username']);
                $msg = "From: Catchalias <$from>\r\nTo: <$to>\r\nSubject: Catchalias test mail\r\nDate: " . date('r')
                    . "\r\nMessage-ID: <" . Util::token(10) . '@' . Address::domain($from) . ">\r\nMIME-Version: 1.0\r\n"
                    . "Content-Type: text/plain; charset=utf-8\r\n\r\n" . t('Sending via SMTP from Catchalias works.') . "\r\n";
                $smtp->send($from, [Address::normalize($to)], $msg);
                $smtp->quit();
                $this->auth->flash('ok', t('SMTP OK – test mail sent to {email}.', ['email' => $to]));
            } catch (MailException $e) {
                $this->auth->flash('error', 'SMTP: ' . $e->getMessage());
            }
        }
        $this->view->redirect('/mailbox');
    }

    // ---------------------------------------------------------- log

    private function eventIndex(): void
    {
        $this->requireUser();
        $this->view->active = 'events';
        $f = ['type' => $this->in('type'), 'q' => $this->in('q'), 'alias' => (int)$this->in('alias')];
        $page = max(1, (int)$this->in('page', '1'));
        $r = $this->events->search($f, $page, 100);
        $this->view->render('events', ['filter' => $f, 'rows' => $r['rows'], 'total' => $r['total'], 'page' => $page]);
    }

    // -------------------------------------------------------- settings

    private function settings(): void
    {
        $this->requireUser();
        $this->view->active = 'settings';
        $s = $this->app->settings();
        if ($this->posted()) {
            $choices = [
                'default_alias_format' => array_keys(array_diff_key(AliasGenerator::FORMATS, ['custom' => 1])),
                'default_alias_domain' => $this->app->domains(),
                'inactive_action' => ['discard', 'bounce'],
                'deleted_action' => ['discard', 'bounce'],
                'unknown_action' => ['discard', 'bounce'],
                'bounce_policy' => ['verified', 'always'],
                'banner_position' => ['top', 'bottom', 'off'],
                'spam_action' => ['forward', 'tag', 'hold'],
                'language' => array_keys(I18n::LANGUAGES),
            ];
            foreach ($choices as $k => $allowed) {
                $v = $this->in($k);
                if (in_array($v, $allowed, true)) {
                    $s->set($k, $v);
                }
            }
            // Show the confirmation already in the newly selected language
            if ($s->get('language') !== '') {
                I18n::setLocale($s->get('language'));
            }
            foreach (['catchall_enabled', 'block_trackers', 'spoof_warning', 'hide_cc', 'strip_read_receipts', 'rewrite_unsubscribe', 'replies_enabled', 'keep_copies'] as $k) {
                $s->set($k, isset($_POST[$k]) ? '1' : '0');
            }
            $s->set('retention_days', (string)max(1, min(3650, (int)$this->in('retention_days', '30'))));
            $s->set('max_bounces_per_hour', (string)max(1, min(1000, (int)$this->in('max_bounces_per_hour', '30'))));
            $s->set('api_label', Util::truncate($this->in('api_label'), 100));
            $regex = $this->in('catchall_regex');
            if ($regex !== '' && @preg_match('/' . str_replace('/', '\/', $regex) . '/i', 'test') === false) {
                $this->auth->flash('error', t('The regular expression is invalid and was not saved.'));
            } else {
                $s->set('catchall_regex', $regex);
            }
            $this->auth->flash('ok', t('Settings saved.'));
            $this->view->redirect('/settings');
        }
        $values = [];
        foreach (array_keys(Settings::DEFAULTS) as $k) {
            $values[$k] = $s->get($k);
        }
        $this->view->render('settings', ['s' => $values, 'domains' => $this->app->domains(), 'defaultDomain' => $this->app->defaultDomain()]);
    }

    private function security(): void
    {
        $user = $this->requireUser();
        $this->view->active = 'settings';
        if ($this->posted()) {
            $action = $this->in('action');
            $full = $this->app->db()->one('SELECT * FROM users WHERE id = ?', [(int)$user['id']]) ?? [];
            if ($action === 'password') {
                $new = (string)($_POST['new'] ?? '');
                if (!password_verify((string)($_POST['current'] ?? ''), (string)$full['password_hash'])) {
                    $this->auth->flash('error', t('The current password is wrong.'));
                } elseif (strlen($new) < 12) {
                    $this->auth->flash('error', t('The new password must be at least 12 characters long.'));
                } elseif ($new !== (string)($_POST['new2'] ?? '')) {
                    $this->auth->flash('error', t('The new passwords do not match.'));
                } else {
                    $this->auth->setPassword((int)$user['id'], $new);
                    $this->auth->flash('ok', t('Password changed.'));
                }
            } elseif ($action === 'totp_start') {
                $_SESSION['totp_pending'] = Totp::generateSecret();
            } elseif ($action === 'totp_enable') {
                $secret = (string)($_SESSION['totp_pending'] ?? '');
                if ($secret !== '' && Totp::verify($secret, $this->in('code'))) {
                    $this->auth->setTotp((int)$user['id'], $secret);
                    unset($_SESSION['totp_pending']);
                    $this->auth->flash('ok', t('Two-factor login is active.'));
                } else {
                    $this->auth->flash('error', t('The code is wrong. Check the time on your phone and try again.'));
                }
            } elseif ($action === 'totp_disable') {
                if (password_verify((string)($_POST['current'] ?? ''), (string)$full['password_hash'])) {
                    $this->auth->setTotp((int)$user['id'], null);
                    $this->auth->flash('ok', t('Two-factor login deactivated.'));
                } else {
                    $this->auth->flash('error', t('The password is wrong.'));
                }
            }
            $this->view->redirect('/settings/security');
        }
        $pending = (string)($_SESSION['totp_pending'] ?? '');
        $this->view->render('security', [
            'hasTotp' => !empty($user['totp_secret']),
            'pending' => $pending,
            'uri' => $pending !== '' ? Totp::uri($pending, (string)$user['username']) : '',
        ]);
    }

    private function tokens(): void
    {
        $this->requireUser();
        $this->view->active = 'settings';
        $tokens = new Tokens($this->app->db());
        if ($this->posted()) {
            if ($this->in('action') === 'delete') {
                $tokens->delete((int)$this->in('id'));
                $this->auth->flash('ok', t('Token revoked.'));
            } else {
                $_SESSION['new_token'] = $tokens->create($this->in('name') ?: 'Bitwarden');
            }
            $this->view->redirect('/settings/tokens');
        }
        $new = $_SESSION['new_token'] ?? null;
        unset($_SESSION['new_token']);
        $this->view->render('tokens', [
            'tokens' => $tokens->all(),
            'newToken' => $new,
            'baseUrl' => $this->app->baseUrl(),
            'domain' => $this->app->defaultDomain(),
        ]);
    }

    private function notFound(): never
    {
        $this->view->render('error', ['title' => t('Not found'), 'message' => t('This page or entry does not exist.')], 404, $this->view->user !== null);
        exit;
    }
}
