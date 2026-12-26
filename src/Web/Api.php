<?php
declare(strict_types=1);

namespace Catchalias\Web;

use Catchalias\App;
use Catchalias\Database;
use Catchalias\Store\Aliases;
use Catchalias\Store\Blocklist;
use Catchalias\Store\Events;
use Catchalias\Store\Labels;
use Catchalias\Store\Recipients;
use Catchalias\Store\Tokens;
use Catchalias\Totp;
use Catchalias\Util;

/**
 * addy.io-compatible REST API.
 *
 * Mirrors the routes, parameters and JSON shapes of addy.io's API (app/Http/Resources in
 * anonaddy/anonaddy) closely enough for Bitwarden/Vaultwarden, the addy.io apps for Android
 * and iOS and the addy.io browser extension. Features Catchalias does not have (usernames,
 * rules, GPG encryption, ...) answer with empty lists or a clear 422 message.
 *
 * Messages are English on purpose: the apps show them as they are, like addy.io's own.
 */
final class Api
{
    /** addy.io version reported to the apps (they refuse instances older than their minimum). */
    public const ADDY_VERSION = '1.7.5';

    private const EXPIRATIONS = ['day' => 86400, 'week' => 7 * 86400, 'month' => 30 * 86400, 'year' => 365 * 86400];
    private const LOGIN_ATTEMPTS = 8;
    private const LOGIN_WINDOW = 900;
    private const MFA_TTL = 300;
    private const FORMATS = ['random_characters', 'random_words', 'uuid', 'custom'];

    private Database $db;
    private Aliases $aliases;
    private Recipients $recipients;
    private Labels $labels;
    private Blocklist $blocklist;
    private Events $events;
    private Tokens $tokens;
    private ?array $token = null;
    private ?array $user = null;
    private string $path = '';
    private ?array $body = null;

    public function __construct(private App $app)
    {
        $this->db = $app->db();
        $this->aliases = new Aliases($this->db);
        $this->recipients = new Recipients($this->db);
        $this->labels = new Labels($this->db);
        $this->blocklist = new Blocklist($this->db);
        $this->events = new Events($this->db);
        $this->tokens = new Tokens($this->db);
    }

    public function handle(string $method, string $path): void
    {
        $this->path = $path;
        $this->cors();
        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }
        try {
            if (str_starts_with($path, '/api/auth/')) {
                $this->auth($method, substr($path, strlen('/api/auth')));
                return;
            }
            $bearer = $this->bearer();
            $this->token = $bearer !== null ? $this->tokens->verify($bearer) : null;
            if ($this->token === null) {
                throw ApiException::message(401, 'Unauthenticated.');
            }
            $this->dispatch($method, '/' . trim(substr($path, strlen('/api/v1')), '/'));
        } catch (ApiException $e) {
            is_string($e->body) ? $this->text($e->body, $e->status) : $this->json($e->body, $e->status);
        }
    }

    // ================================================================ routing

    /** @return array<int, array{0:string,1:string,2:callable}> */
    private function routes(): array
    {
        return [
            // Aliases
            ['GET', '/aliases', $this->aliasIndex(...)],
            ['POST', '/aliases', $this->aliasStore(...)],
            ['POST', '/aliases/{action}/bulk', $this->aliasBulk(...)],
            ['GET', '/aliases/{id}', $this->aliasShow(...)],
            ['PATCH', '/aliases/{id}', $this->aliasUpdate(...)],
            ['DELETE', '/aliases/{id}', $this->aliasDestroy(...)],
            ['PATCH', '/aliases/{id}/restore', $this->aliasRestore(...)],
            ['POST', '/aliases/{id}/restore', $this->aliasRestore(...)],
            ['DELETE', '/aliases/{id}/forget', $this->aliasForget(...)],
            ['POST', '/active-aliases', fn() => $this->aliasActivate($this->inputId())],
            ['DELETE', '/active-aliases/{id}', $this->aliasDeactivate(...)],
            ['POST', '/pinned-aliases', fn() => $this->aliasPin($this->inputId(), true)],
            ['DELETE', '/pinned-aliases/{id}', fn(string $id) => $this->aliasPin($id, false)],
            ['POST', '/attached-recipients-only', fn() => $this->unsupported('Catchalias always forwards to the recipients attached to an alias (or the default recipient if none are attached).')],
            ['DELETE', '/attached-recipients-only/{id}', fn(string $id) => $this->noContent($this->findAlias($id))],
            ['POST', '/alias-recipients', $this->aliasRecipients(...)],
            ['POST', '/alias-labels', $this->aliasLabels(...)],
            // Labels
            ['GET', '/labels', $this->labelIndex(...)],
            ['POST', '/labels', $this->labelStore(...)],
            ['GET', '/labels/{id}', fn(string $id) => $this->json(['data' => $this->presentLabel($this->findLabel($id))])],
            ['PATCH', '/labels/{id}', $this->labelUpdate(...)],
            ['DELETE', '/labels/{id}', $this->labelDestroy(...)],
            // Recipients
            ['GET', '/recipients', $this->recipientIndex(...)],
            ['POST', '/recipients', $this->recipientStore(...)],
            ['POST', '/recipients/email/resend', fn() => $this->json(['message' => 'Recipients in Catchalias are always verified.'])],
            ['GET', '/recipients/{id}', fn(string $id) => $this->json(['data' => $this->presentRecipient($this->findRecipient($id))])],
            ['PATCH', '/recipients/{id}', $this->recipientUpdate(...)],
            ['DELETE', '/recipients/{id}', $this->recipientDestroy(...)],
            ['POST', '/active-recipients', fn() => $this->recipientToggle($this->inputId(), 'active', true)],
            ['DELETE', '/active-recipients/{id}', fn(string $id) => $this->recipientToggle($id, 'active', false)],
            ['POST', '/allowed-recipients', fn() => $this->recipientToggle($this->inputId(), 'can_reply_send', true)],
            ['DELETE', '/allowed-recipients/{id}', fn(string $id) => $this->recipientToggle($id, 'can_reply_send', false)],
            ['POST', '/encrypted-recipients', fn() => $this->unsupportedEncryption()],
            ['POST', '/inline-encrypted-recipients', fn() => $this->unsupportedEncryption()],
            ['POST', '/protected-headers-recipients', fn() => $this->unsupportedEncryption()],
            ['POST', '/remove-pgp-keys-recipients', fn() => $this->unsupportedEncryption()],
            ['POST', '/remove-pgp-signatures-recipients', fn() => $this->unsupportedEncryption()],
            ['PATCH', '/recipient-keys/{id}', fn() => $this->unsupportedEncryption()],
            ['DELETE', '/encrypted-recipients/{id}', fn(string $id) => $this->noContent($this->findRecipient($id))],
            ['DELETE', '/inline-encrypted-recipients/{id}', fn(string $id) => $this->noContent($this->findRecipient($id))],
            ['DELETE', '/protected-headers-recipients/{id}', fn(string $id) => $this->noContent($this->findRecipient($id))],
            ['DELETE', '/remove-pgp-keys-recipients/{id}', fn(string $id) => $this->noContent($this->findRecipient($id))],
            ['DELETE', '/remove-pgp-signatures-recipients/{id}', fn(string $id) => $this->noContent($this->findRecipient($id))],
            ['DELETE', '/recipient-keys/{id}', fn(string $id) => $this->noContent($this->findRecipient($id))],
            // Domains (from config/config.php)
            ['GET', '/domains', fn() => $this->json(['data' => array_map($this->presentDomain(...), $this->app->domains())])],
            ['POST', '/domains', fn() => throw ApiException::validation('domain', 'Domains are configured in config/config.php on Catchalias.')],
            ['GET', '/domains/{id}', fn(string $id) => $this->json(['data' => $this->presentDomain($this->findDomain($id))])],
            ['PATCH', '/domains/{id}', $this->domainUpdate(...)],
            ['DELETE', '/domains/{id}', fn(string $id) => $this->unsupported('Domains are configured in config/config.php on Catchalias.', $this->findDomain($id))],
            ['PATCH', '/domains/{id}/default-recipient', fn(string $id) => $this->unsupported('Catchalias uses one default recipient for all domains. Change it on the Recipients page of the web interface.', $this->findDomain($id))],
            ['POST', '/domains/{id}/check-sending', fn(string $id) => $this->json(['success' => true, 'message' => 'Catchalias sends through your hosting mailbox.', 'data' => $this->presentDomain($this->findDomain($id))])],
            ['POST', '/active-domains', fn() => $this->json(['data' => $this->presentDomain($this->findDomain($this->inputId()))])],
            ['DELETE', '/active-domains/{id}', fn(string $id) => $this->unsupported('Domains cannot be deactivated in Catchalias. Remove the domain from config/config.php instead.', $this->findDomain($id))],
            ['POST', '/catch-all-domains', fn() => $this->catchAll($this->inputId(), true)],
            ['DELETE', '/catch-all-domains/{id}', fn(string $id) => $this->catchAll($id, false)],
            ['POST', '/shared-with-family-domains', fn() => $this->unsupported('Family plans are not available on Catchalias.')],
            ['DELETE', '/shared-with-family-domains/{id}', fn(string $id) => $this->noContent($this->findDomain($id))],
            ['POST', '/default-attached-recipients-only-domains', fn() => $this->unsupported('Catchalias always forwards to the recipients attached to an alias.')],
            ['DELETE', '/default-attached-recipients-only-domains/{id}', fn(string $id) => $this->noContent($this->findDomain($id))],
            // Usernames and rules do not exist in Catchalias
            ['GET', '/usernames', fn() => $this->json(['data' => []])],
            ['POST', '/usernames', fn() => throw ApiException::validation('username', 'Additional usernames are not supported by Catchalias.')],
            ['GET', '/rules', fn() => $this->json(['data' => []])],
            ['POST', '/rules', fn() => $this->unsupported('Rules are not supported by Catchalias. Use the blocklist instead.')],
            ['POST', '/reorder-rules', fn() => $this->json(['message' => 'Nothing to reorder.'])],
            // Failed deliveries (from the log)
            ['GET', '/failed-deliveries', $this->failedIndex(...)],
            ['POST', '/failed-deliveries/delete/bulk', $this->failedDestroyBulk(...)],
            ['GET', '/failed-deliveries/{id}', fn(string $id) => $this->json(['data' => $this->presentFailed($this->findFailed($id))])],
            ['DELETE', '/failed-deliveries/{id}', fn(string $id) => $this->noContent($this->events->delete((int)$this->findFailed($id)['id']))],
            ['GET', '/failed-deliveries/{id}/download', fn(string $id) => throw ApiException::message(404, $this->findFailed($id) ? 'The message is not stored. Look for it in the Catchalias/Bounces folder of the mailbox.' : '')],
            ['POST', '/failed-deliveries/{id}/resend', fn(string $id) => $this->unsupported('Resending is not supported by Catchalias.', $this->findFailed($id))],
            // Blocklist
            ['GET', '/blocklist', $this->blockIndex(...)],
            ['POST', '/blocklist', $this->blockStore(...)],
            ['POST', '/blocklist/store/bulk', $this->blockStoreBulk(...)],
            ['POST', '/blocklist/delete/bulk', $this->blockDestroyBulk(...)],
            ['DELETE', '/blocklist/{id}', fn(string $id) => $this->noContent($this->blocklist->delete((int)$this->findBlock($id)['id']))],
            // Account
            ['GET', '/account-details', fn() => $this->json(['data' => $this->presentAccount()])],
            ['GET', '/domain-options', $this->domainOptions(...)],
            ['GET', '/app-version', $this->appVersion(...)],
            ['GET', '/api-token-details', fn() => $this->json([
                'name' => (string)$this->token['name'],
                'created_at' => $this->ts($this->token['created_at']),
                'expires_at' => $this->ts($this->token['expires_at'] ?? null),
            ])],
            ['GET', '/account-notifications', fn() => $this->json(['data' => []])],
        ];
    }

    private function dispatch(string $method, string $sub): void
    {
        $pathMatched = false;
        foreach ($this->routes() as [$m, $pattern, $handler]) {
            $regex = '#^' . preg_replace('#\\\\\{[a-z]+\\\\\}#', '([^/]+)', preg_quote($pattern, '#')) . '$#';
            if (!preg_match($regex, $sub, $args)) {
                continue;
            }
            $pathMatched = true;
            if ($m === $method) {
                $handler(...array_slice($args, 1));
                return;
            }
        }
        throw $pathMatched ? ApiException::message(405, 'Method not allowed.') : ApiException::message(404, 'Not Found.');
    }

    // ================================================================ authentication (/api/auth)

    private function auth(string $method, string $sub): void
    {
        if ($method !== 'POST') {
            throw ApiException::message(405, 'Method not allowed.');
        }
        match ($sub) {
            '/login' => $this->login(),
            '/mfa' => $this->mfa(),
            '/logout' => $this->logout(),
            default => throw ApiException::message(404, 'Not available on Catchalias.'),
        };
    }

    private function login(): void
    {
        $in = $this->input();
        $this->throttle();
        $username = trim((string)($in['username'] ?? ''));
        $password = (string)($in['password'] ?? '');
        if ($username === '' || $password === '') {
            throw ApiException::validation($username === '' ? 'username' : 'password', 'The username and password fields are required.');
        }
        $user = $this->db->one('SELECT * FROM users WHERE username = ?', [$username]);
        if ($user === null || !password_verify($password, (string)$user['password_hash'])) {
            if ($user === null) {
                password_hash($password, PASSWORD_DEFAULT); // equalise timing
            }
            $this->failedAttempt();
            throw ApiException::message(401, 'The provided credentials are incorrect.');
        }
        if (!empty($user['totp_secret'])) {
            $this->json([
                'message' => "OTP required, please make a request to /api/auth/mfa with the 'mfa_key', 'otp' and 'device_name'.",
                'mfa_key' => $this->mfaKey((int)$user['id']),
                'csrf_token' => 'deprecated',
            ], 422);
            return;
        }
        $this->issueToken($in);
    }

    private function mfa(): void
    {
        $in = $this->input();
        $this->throttle();
        $userId = $this->checkMfaKey((string)($in['mfa_key'] ?? ''));
        $user = $this->db->one('SELECT * FROM users WHERE id = ?', [$userId]);
        if ($user === null || empty($user['totp_secret'])) {
            throw ApiException::message(401, 'Invalid mfa_key.');
        }
        if (!Totp::verify((string)$user['totp_secret'], trim((string)($in['otp'] ?? '')))) {
            $this->failedAttempt();
            throw ApiException::message(401, "The 'One Time Password' typed was wrong.");
        }
        $this->issueToken($in);
    }

    private function logout(): void
    {
        $bearer = $this->bearer();
        $token = $bearer !== null ? $this->tokens->verify($bearer) : null;
        if ($token === null) {
            throw ApiException::message(401, 'Unauthenticated.');
        }
        $this->tokens->delete((int)$token['id']);
        http_response_code(204);
    }

    private function issueToken(array $in): void
    {
        $this->db->run('DELETE FROM login_attempts WHERE ip = ?', [Util::clientIp()]);
        $expiration = (string)($in['expiration'] ?? '');
        $expiresAt = isset(self::EXPIRATIONS[$expiration]) ? Util::now() + self::EXPIRATIONS[$expiration] : null;
        $name = Util::truncate(trim((string)($in['device_name'] ?? '')) ?: 'addy.io app', 100);
        $plain = $this->tokens->create($name, $expiresAt);
        $row = $this->tokens->find($plain) ?? [];
        $this->json([
            'api_key' => $plain,
            'name' => $name,
            'created_at' => $this->ts($row['created_at'] ?? Util::now()),
            'expires_at' => $this->ts($expiresAt),
        ]);
    }

    private function throttle(): void
    {
        $n = (int)$this->db->value('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at > ?', [Util::clientIp(), time() - self::LOGIN_WINDOW]);
        if ($n >= self::LOGIN_ATTEMPTS) {
            throw ApiException::message(429, 'Too many attempts, please try again in 15 minutes.');
        }
    }

    private function failedAttempt(): void
    {
        $this->db->insert('login_attempts', ['ip' => Util::clientIp(), 'created_at' => time()]);
    }

    /** Signed, short-lived key for the second login step (no server-side state needed). */
    private function mfaKey(int $userId): string
    {
        $payload = rtrim(strtr(base64_encode(json_encode(['u' => $userId, 'e' => time() + self::MFA_TTL])), '+/', '-_'), '=');
        return $payload . '.' . hash_hmac('sha256', 'mfa|' . $payload, $this->secret());
    }

    private function checkMfaKey(string $key): int
    {
        [$payload, $sig] = array_pad(explode('.', $key, 2), 2, '');
        if ($payload === '' || !hash_equals(hash_hmac('sha256', 'mfa|' . $payload, $this->secret()), $sig)) {
            throw ApiException::message(401, 'Invalid mfa_key.');
        }
        $data = json_decode((string)base64_decode(strtr($payload, '-_', '+/')), true);
        if (!is_array($data) || !isset($data['u'], $data['e'])) {
            throw ApiException::message(401, 'Invalid mfa_key.');
        }
        if ((int)$data['e'] < time()) {
            throw ApiException::message(401, 'mfa_key expired, please request a new one at /api/auth/login.');
        }
        return (int)$data['u'];
    }

    private function secret(): string
    {
        return (string)($this->app->config['app']['secret'] ?? '');
    }

    // ================================================================ aliases

    private function aliasIndex(): void
    {
        $filter = $this->arr($_GET['filter'] ?? []);
        $deleted = (string)($filter['deleted'] ?? ($_GET['deleted'] ?? ''));
        if ($deleted === 'only') {
            $statuses = ['deleted'];
        } else {
            $statuses = $deleted === 'with' ? ['active', 'inactive', 'deleted'] : ['active', 'inactive'];
            $active = (string)($filter['active'] ?? '');
            if ($active === 'true') {
                $statuses = ['active'];
            } elseif ($active === 'false') {
                $statuses = array_values(array_diff($statuses, ['active']));
            }
        }
        $f = ['status' => $statuses, 'q' => trim((string)($filter['search'] ?? '')), 'order' => $this->aliasOrder((string)($_GET['sort'] ?? ''))];
        $pinned = (string)($filter['pinned'] ?? '');
        if ($pinned === 'true' || $pinned === 'false') {
            $f['pinned'] = $pinned === 'true';
        }
        if ((string)($filter['label'] ?? '') !== '') {
            $f['label'] = $this->intId((string)$filter['label']) ?: -1;
        }
        if ((string)($_GET['recipient'] ?? '') !== '') {
            $rid = $this->intId((string)$_GET['recipient']);
            $f['recipient'] = $rid;
            $f['recipient_is_default'] = $rid > 0 && $rid === $this->recipients->defaultId();
        }
        if ((string)($_GET['domain'] ?? '') !== '') {
            $f['domain'] = $this->domainName((string)$_GET['domain']) ?? '#none';
        }
        [$num, $size] = $this->pageParams(100);
        if ((string)($_GET['username'] ?? '') !== '') {
            $this->json($this->paginate([], 0, $num, $size)); // there are no usernames
            return;
        }
        $r = $this->aliases->search($f, $num, $size);
        $this->json($this->paginate($this->presentAliases($r['rows']), $r['total'], $num, $size));
    }

    private function aliasOrder(string $sort): string
    {
        $dir = str_starts_with($sort, '-') ? 'DESC' : 'ASC';
        $greatest = $this->db->driver === 'mysql' ? 'GREATEST' : 'MAX';
        $col = match (ltrim($sort, '-')) {
            'local_part' => 'a.local_part',
            'domain' => 'a.domain',
            'email' => 'a.email',
            'emails_forwarded' => 'a.emails_forwarded',
            'emails_blocked' => 'a.emails_blocked',
            'emails_replied' => 'a.emails_replied',
            'emails_sent' => 'a.emails_sent',
            'last_forwarded' => 'a.last_forwarded_at',
            'last_blocked' => 'a.last_blocked_at',
            'last_replied' => 'a.last_replied_at',
            'last_sent' => 'a.last_sent_at',
            'last_used' => $greatest . '(COALESCE(a.last_forwarded_at, 0), COALESCE(a.last_replied_at, 0), COALESCE(a.last_sent_at, 0))',
            'active' => "CASE WHEN a.status = 'active' THEN 1 ELSE 0 END",
            'created_at' => 'a.created_at',
            'updated_at' => 'a.updated_at',
            'deleted_at' => 'a.deleted_at',
            default => null,
        };
        // pinned aliases first, like addy.io
        return 'a.pinned DESC, ' . ($col !== null ? "$col $dir, " : '') . 'a.created_at DESC, a.id DESC';
    }

    private function aliasShow(string $id): void
    {
        $this->json(['data' => $this->presentAlias($this->findAlias($id))]);
    }

    private function aliasStore(): void
    {
        $in = $this->input();
        if ($this->events->countSince('created', time() - 3600, null, 'api') >= 200) {
            throw ApiException::message(429, 'You have reached your hourly limit for creating new aliases');
        }
        $domain = strtolower(trim((string)($in['domain'] ?? '')));
        if ($domain === '' || $domain === 'anonaddy.me' || $domain === 'addy.io') {
            $domain = $this->app->defaultDomain();
        }
        if (!in_array($domain, $this->app->domains(), true)) {
            throw ApiException::validation('domain', 'The selected domain is invalid.');
        }
        $format = (string)($in['format'] ?? '');
        $format = match (true) {
            in_array($format, self::FORMATS, true) => $format,
            in_array($format, ['random_male_name', 'random_female_name', 'random_noun'], true) => 'random_words',
            default => $this->app->settings()->get('default_alias_format'),
        };
        $local = strtolower(trim((string)($in['local_part'] ?? '')));
        if ($format === 'custom') {
            $local = explode('+', $local, 2)[0]; // addy.io extensions ("name+ext") are not supported
            if ($local === '') {
                throw ApiException::validation('local_part', 'The local part field is required.');
            }
        }
        $recipientIds = $this->checkRecipientIds($in['recipient_ids'] ?? null);
        $labelIds = $this->checkLabelIds($in['label_ids'] ?? null);
        $description = trim((string)($in['description'] ?? ''));
        $fromApp = $this->isAddyClient();
        try {
            $alias = $this->app->generator()->create($domain, $format, $format === 'custom' ? $local : '', [
                'description' => $description !== '' ? Util::truncate($description, 1000) : null,
                'created_via' => $fromApp ? 'app' : 'api',
            ]);
        } catch (\InvalidArgumentException $e) {
            throw ApiException::validation('local_part', $e->getMessage());
        }
        $id = (int)$alias['id'];
        if ($labelIds !== null) {
            $this->aliases->setLabels($id, $labelIds);
        } elseif (!$fromApp && ($label = trim($this->app->settings()->get('api_label'))) !== '') {
            $this->aliases->addLabel($id, $this->labels->ensure($label));
        }
        if ($recipientIds) {
            $this->aliases->setRecipients($id, $recipientIds);
        }
        $this->events->log('created', $id, 'api', $alias['email'], null,
            $description !== '' ? t('Created via API: {description}', ['description' => $description]) : t('Created via API'));
        $this->json(['data' => $this->presentAlias($this->aliases->find($id) ?? $alias)], 201);
    }

    private function aliasUpdate(string $id): void
    {
        $alias = $this->findAlias($id);
        $in = $this->input();
        $data = [];
        foreach (['description' => 1000, 'from_name' => 190] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $v = $in[$k] === null ? '' : trim((string)$in[$k]);
                $data[$k] = $v === '' ? null : Util::truncate($v, $max);
            }
        }
        $this->aliases->update((int)$alias['id'], $data);
        $this->aliasShow($id);
    }

    private function aliasDestroy(string $id): void
    {
        $alias = $this->findAlias($id);
        $this->aliases->setStatus((int)$alias['id'], 'deleted');
        http_response_code(204);
    }

    private function aliasRestore(string $id): void
    {
        $alias = $this->findAlias($id);
        if ($alias['status'] === 'deleted') {
            $this->aliases->setStatus((int)$alias['id'], 'active');
        }
        $this->aliasShow($id);
    }

    private function aliasForget(string $id): void
    {
        $this->aliases->forget((int)$this->findAlias($id)['id']);
        http_response_code(204);
    }

    private function aliasActivate(string $id): void
    {
        $alias = $this->findAlias($id);
        if ($alias['status'] === 'deleted') {
            throw ApiException::message(422, 'You need to restore this alias before you can activate it');
        }
        $this->aliases->setStatus((int)$alias['id'], 'active');
        $this->aliasShow($id);
    }

    private function aliasDeactivate(string $id): void
    {
        $alias = $this->findAlias($id);
        if ($alias['status'] === 'active') {
            $this->aliases->setStatus((int)$alias['id'], 'inactive');
        }
        http_response_code(204);
    }

    private function aliasPin(string $id, bool $pin): void
    {
        $alias = $this->findAlias($id);
        $this->aliases->update((int)$alias['id'], ['pinned' => $pin ? 1 : 0]);
        $pin ? $this->aliasShow($id) : http_response_code(204);
    }

    private function aliasRecipients(): void
    {
        $in = $this->input();
        $alias = $this->findAlias((string)($in['alias_id'] ?? ''));
        $this->aliases->setRecipients((int)$alias['id'], $this->checkRecipientIds($in['recipient_ids'] ?? []) ?? []);
        $this->aliasShow((string)$alias['id']);
    }

    private function aliasLabels(): void
    {
        $in = $this->input();
        $alias = $this->findAlias((string)($in['alias_id'] ?? ''));
        $this->aliases->setLabels((int)$alias['id'], $this->checkLabelIds($in['label_ids'] ?? []) ?? []);
        $this->aliasShow((string)$alias['id']);
    }

    private function aliasBulk(string $action): void
    {
        $in = $this->input();
        $ids = $this->inputIds($in['ids'] ?? null);
        if ($ids === []) {
            throw ApiException::validation('ids', 'The ids field is required.');
        }
        $rows = $this->db->all('SELECT * FROM aliases WHERE id IN (' . Database::placeholders(count($ids)) . ') ORDER BY id', $ids);
        if ($rows === []) {
            throw ApiException::message(404, 'No aliases found');
        }
        if ($action === 'get') {
            $this->json(['data' => $this->presentAliases($rows)]);
            return;
        }
        // validate before changing anything
        $recipientIds = $action === 'recipients' ? ($this->checkRecipientIds($in['recipient_ids'] ?? []) ?? []) : [];
        $labelIds = $action === 'labels' ? ($this->checkLabelIds($in['label_ids'] ?? []) ?? []) : [];
        $deletedRows = array_filter($rows, static fn(array $a): bool => $a['status'] === 'deleted');
        $liveRows = array_filter($rows, static fn(array $a): bool => $a['status'] !== 'deleted');
        [$targets, $verb, $apply] = match ($action) {
            'activate' => [array_filter($rows, static fn($a) => $a['status'] !== 'active'), 'activated', fn(array $a) => $this->aliases->setStatus((int)$a['id'], 'active')],
            'deactivate' => [array_filter($rows, static fn($a) => $a['status'] === 'active'), 'deactivated', fn(array $a) => $this->aliases->setStatus((int)$a['id'], 'inactive')],
            'pin' => [$rows, 'pinned', fn(array $a) => $this->aliases->update((int)$a['id'], ['pinned' => 1])],
            'unpin' => [$rows, 'unpinned', fn(array $a) => $this->aliases->update((int)$a['id'], ['pinned' => 0])],
            'delete' => [$liveRows, 'deleted', fn(array $a) => $this->aliases->setStatus((int)$a['id'], 'deleted')],
            'restore' => [$deletedRows, 'restored', fn(array $a) => $this->aliases->setStatus((int)$a['id'], 'active')],
            'forget' => [$rows, 'forgotten', fn(array $a) => $this->aliases->forget((int)$a['id'])],
            'recipients' => [$rows, 'updated', fn(array $a) => $this->aliases->setRecipients((int)$a['id'], $recipientIds)],
            'labels' => [$rows, 'updated', fn(array $a) => $this->aliases->setLabels((int)$a['id'], $labelIds)],
            default => throw ApiException::message(404, 'Not Found.'),
        };
        if ($action === 'activate') {
            $targets = array_filter($targets, static fn($a) => $a['status'] !== 'deleted');
            if ($targets === [] && $deletedRows !== []) {
                throw new ApiException(422, [
                    'message' => count($deletedRows) === 1 ? 'You need to restore this alias before you can activate it' : 'You need to restore these aliases before you can activate them',
                    'ids' => array_map(static fn($a) => (string)$a['id'], array_values($deletedRows)),
                ]);
            }
        }
        if ($targets === []) {
            throw ApiException::message(404, 'No aliases found');
        }
        $this->db->tx(function () use ($targets, $apply): void {
            foreach ($targets as $a) {
                $apply($a);
            }
        });
        $n = count($targets);
        $what = in_array($action, ['recipients', 'labels'], true) ? " $action" : '';
        $this->json([
            'message' => ($n === 1 ? '1 alias' : "$n aliases") . $what . " $verb successfully",
            'ids' => array_map(static fn($a) => (string)$a['id'], array_values($targets)),
        ]);
    }

    private function findAlias(string $id): array
    {
        $alias = $this->aliases->find($this->intId($id));
        if ($alias === null) {
            throw ApiException::message(404, 'Alias not found.');
        }
        return $alias;
    }

    /** @return int[]|null null = not given */
    private function checkRecipientIds(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $ids = $this->inputIds($raw);
        if (count($ids) > 10 || count($this->recipients->findMany($ids)) !== count($ids)) {
            throw ApiException::validation('recipient_ids', 'Invalid recipient.');
        }
        return $ids;
    }

    /** @return int[]|null null = not given */
    private function checkLabelIds(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $ids = $this->inputIds($raw);
        foreach ($ids as $id) {
            if ($this->labels->find($id) === null) {
                throw ApiException::validation('label_ids', 'Invalid label.');
            }
        }
        return $ids;
    }

    // ================================================================ labels

    private function labelIndex(): void
    {
        $search = Util::lower(trim((string)($this->arr($_GET['filter'] ?? [])['search'] ?? '')));
        $rows = array_filter($this->labels->all(), static fn(array $l): bool => $search === '' || str_contains(Util::lower((string)$l['name']), $search));
        $this->json(['data' => array_map($this->presentLabel(...), array_values($rows))]);
    }

    private function labelStore(): void
    {
        $in = $this->input();
        $name = $this->labelName($in);
        if ($this->labels->findByName($name) !== null) {
            throw ApiException::validation('name', 'The name has already been taken.');
        }
        $id = $this->labels->create($name, $this->labelColour($in));
        $this->json(['data' => $this->presentLabel($this->labels->find($id) ?? [])], 201);
    }

    private function labelUpdate(string $id): void
    {
        $label = $this->findLabel($id);
        $in = $this->input();
        $name = array_key_exists('name', $in) ? $this->labelName($in) : (string)$label['name'];
        $other = $this->labels->findByName($name);
        if ($other !== null && (int)$other['id'] !== (int)$label['id']) {
            throw ApiException::validation('name', 'The name has already been taken.');
        }
        $this->labels->update((int)$label['id'], $name, array_key_exists('colour', $in) ? $this->labelColour($in) : (string)$label['color']);
        $this->json(['data' => $this->presentLabel($this->labels->find((int)$label['id']) ?? [])]);
    }

    private function labelDestroy(string $id): void
    {
        $this->labels->delete((int)$this->findLabel($id)['id']);
        http_response_code(204);
    }

    private function labelName(array $in): string
    {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 50) {
            throw ApiException::validation('name', 'The name field is required and may not be longer than 50 characters.');
        }
        return $name;
    }

    private function labelColour(array $in): string
    {
        $c = strtolower(trim((string)($in['colour'] ?? '')));
        return in_array($c, Labels::COLORS, true) ? $c : Labels::COLORS[0];
    }

    private function findLabel(string $id): array
    {
        $l = $this->labels->find($this->intId($id));
        if ($l === null) {
            throw ApiException::message(404, 'Label not found.');
        }
        return $l;
    }

    // ================================================================ recipients

    private function recipientIndex(): void
    {
        $filter = $this->arr($_GET['filter'] ?? []);
        if ((string)($filter['verified'] ?? '') === 'false') {
            $this->json(['data' => []]); // all recipients are verified
            return;
        }
        $withCount = (string)($filter['alias_count'] ?? ($_GET['alias_count'] ?? '')) !== 'false';
        $rows = $this->recipients->all();
        usort($rows, static fn(array $a, array $b): int => [(int)$b['created_at'], (int)$b['id']] <=> [(int)$a['created_at'], (int)$a['id']]);
        $this->json(['data' => array_map(fn(array $r) => $this->presentRecipient($r, $withCount), $rows)]);
    }

    private function recipientStore(): void
    {
        $email = trim((string)($this->input()['email'] ?? ''));
        try {
            $id = $this->recipients->add($email, '', $this->app->domains());
        } catch (\InvalidArgumentException $e) {
            throw ApiException::validation('email', $e->getMessage());
        }
        $this->json(['data' => $this->presentRecipient($this->findRecipient((string)$id))], 201);
    }

    private function recipientUpdate(string $id): void
    {
        $r = $this->findRecipient($id);
        $in = $this->input();
        if (array_key_exists('description', $in)) {
            $this->recipients->update((int)$r['id'], ['label' => $in['description'] === null ? null : (string)$in['description']]);
        }
        $this->json(['data' => $this->presentRecipient($this->findRecipient($id))]);
    }

    private function recipientDestroy(string $id): void
    {
        $r = $this->findRecipient($id);
        if ((int)$r['is_default'] === 1) {
            throw ApiException::message(403, "You can't delete your default recipient");
        }
        $this->recipients->delete((int)$r['id']);
        http_response_code(204);
    }

    private function recipientToggle(string $id, string $field, bool $on): void
    {
        $r = $this->findRecipient($id);
        if ($field === 'active' && !$on && (int)$r['is_default'] === 1) {
            throw ApiException::message(403, "You can't deactivate your default recipient");
        }
        $this->recipients->update((int)$r['id'], [$field => $on]);
        $on ? $this->json(['data' => $this->presentRecipient($this->findRecipient($id))]) : http_response_code(204);
    }

    private function findRecipient(string $id): array
    {
        $r = $this->recipients->find($this->intId($id));
        if ($r === null) {
            throw ApiException::message(404, 'Recipient not found.');
        }
        return $r;
    }

    private function unsupportedEncryption(): never
    {
        $this->unsupported('GPG/OpenPGP encryption is not supported by Catchalias.');
    }

    // ================================================================ domains

    private function domainUpdate(string $id): void
    {
        $domain = $this->findDomain($id);
        $in = $this->input();
        $s = $this->app->settings();
        if (array_key_exists('from_name', $in) && trim((string)$in['from_name']) !== '') {
            throw ApiException::validation('from_name', 'A sender name per domain is not supported by Catchalias. Set it per alias instead.');
        }
        if (array_key_exists('description', $in)) {
            $all = $s->json('domain_descriptions');
            $desc = trim((string)($in['description'] ?? ''));
            if ($desc === '') {
                unset($all[$domain]);
            } else {
                $all[$domain] = Util::truncate($desc, 200);
            }
            $s->set('domain_descriptions', (string)json_encode($all, JSON_UNESCAPED_UNICODE));
        }
        if (array_key_exists('auto_create_regex', $in)) {
            $regex = trim((string)($in['auto_create_regex'] ?? ''));
            if ($regex !== '' && @preg_match('/' . str_replace('/', '\/', $regex) . '/i', 'test') === false) {
                throw ApiException::validation('auto_create_regex', 'The regular expression is invalid.');
            }
            $s->set('catchall_regex', $regex);
        }
        $this->json(['data' => $this->presentDomain($domain)]);
    }

    /** Catch-all is one setting for all domains in Catchalias. */
    private function catchAll(string $id, bool $on): void
    {
        $domain = $this->findDomain($id);
        $this->app->settings()->set('catchall_enabled', $on ? '1' : '0');
        $on ? $this->json(['data' => $this->presentDomain($domain)]) : http_response_code(204);
    }

    private function domainId(string $domain): string
    {
        return substr(hash('sha256', 'domain|' . $domain), 0, 12);
    }

    private function domainName(string $id): ?string
    {
        foreach ($this->app->domains() as $d) {
            if ($this->domainId($d) === $id || $d === strtolower($id)) {
                return $d;
            }
        }
        return null;
    }

    private function findDomain(string $id): string
    {
        return $this->domainName($id) ?? throw ApiException::message(404, 'Domain not found.');
    }

    private function domainOptions(): void
    {
        $this->json([
            'data' => $this->app->domains(),
            'sharedDomains' => [],
            'defaultAliasDomain' => $this->app->defaultDomain(),
            'defaultAliasFormat' => $this->defaultFormat(),
        ]);
    }

    private function appVersion(): void
    {
        $v = (string)($this->app->config['app']['addy_api_version'] ?? self::ADDY_VERSION);
        $p = array_map('intval', explode('.', $v) + [0, 0, 0]);
        $this->json(['version' => $v, 'major' => $p[0], 'minor' => $p[1], 'patch' => $p[2]]);
    }

    // ================================================================ failed deliveries

    private function failedIndex(): void
    {
        [$num, $size] = $this->pageParams(100);
        $type = (string)($this->arr($_GET['filter'] ?? [])['email_type'] ?? '');
        if ($type === 'inbound' || $type === 'inbound_quarantined') {
            $this->json($this->paginate([], 0, $num, $size)); // Catchalias only records failed outbound deliveries
            return;
        }
        $total = (int)$this->db->value("SELECT COUNT(*) FROM events WHERE type = 'failed'");
        $rows = $this->db->all("SELECT e.*, a.email AS alias_email, a.description AS alias_description FROM events e"
            . " LEFT JOIN aliases a ON a.id = e.alias_id WHERE e.type = 'failed' ORDER BY e.id DESC LIMIT ? OFFSET ?",
            [$size, ($num - 1) * $size]);
        $this->json($this->paginate(array_map($this->presentFailed(...), $rows), $total, $num, $size));
    }

    private function failedDestroyBulk(): void
    {
        $ids = $this->inputIds($this->input()['ids'] ?? null);
        $found = $ids === [] ? [] : array_map('intval', array_column($this->db->all(
            "SELECT id FROM events WHERE type = 'failed' AND id IN (" . Database::placeholders(count($ids)) . ')', $ids), 'id'));
        if ($found === []) {
            throw ApiException::message(404, 'No failed deliveries found');
        }
        foreach ($found as $id) {
            $this->events->delete($id);
        }
        $n = count($found);
        $this->json(['message' => ($n === 1 ? '1 failed delivery' : "$n failed deliveries") . ' deleted successfully', 'ids' => array_map('strval', $found)]);
    }

    private function findFailed(string $id): array
    {
        $e = $this->events->find($this->intId($id));
        if ($e === null || $e['type'] !== 'failed') {
            throw ApiException::message(404, 'Failed delivery not found.');
        }
        return $e;
    }

    // ================================================================ blocklist

    private function blockIndex(): void
    {
        $filter = $this->arr($_GET['filter'] ?? []);
        $where = [];
        $p = [];
        if (($s = trim((string)($filter['search'] ?? ''))) !== '') {
            $where[] = "LOWER(value) LIKE ? ESCAPE '!'";
            $p[] = Database::like(Util::lower($s));
        }
        if (in_array($filter['type'] ?? '', ['email', 'domain'], true)) {
            $where[] = 'type = ?';
            $p[] = $filter['type'];
        }
        $sort = (string)($_GET['sort'] ?? '-created_at');
        $col = match (ltrim($sort, '-')) {
            'value' => 'value',
            'blocked' => 'hits',
            'last_blocked' => 'last_hit_at',
            default => 'created_at',
        };
        $dir = str_starts_with($sort, '-') || !in_array(ltrim($sort, '-'), ['value', 'blocked', 'last_blocked', 'created_at'], true) ? 'DESC' : 'ASC';
        [$num, $size] = $this->pageParams(100);
        $sql = ' FROM blocklist' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        $total = (int)$this->db->value('SELECT COUNT(*)' . $sql, $p);
        $rows = $this->db->all('SELECT *' . $sql . " ORDER BY $col $dir, id DESC LIMIT ? OFFSET ?", [...$p, $size, ($num - 1) * $size]);
        $this->json($this->paginate(array_map($this->presentBlock(...), $rows), $total, $num, $size));
    }

    private function blockStore(): void
    {
        $in = $this->input();
        $id = $this->addBlock((string)($in['type'] ?? ''), (string)($in['value'] ?? ''));
        $this->json(['data' => $this->presentBlock($this->blocklist->find($id) ?? [])], 201);
    }

    private function blockStoreBulk(): void
    {
        $in = $this->input();
        $values = array_values(array_unique(array_filter(array_map(static fn($v) => strtolower(trim((string)$v)), (array)($in['values'] ?? [])))));
        if ($values === [] || count($values) > 100) {
            throw ApiException::validation('values', 'Please provide between 1 and 100 values.');
        }
        $created = [];
        $skipped = 0;
        foreach ($values as $v) {
            if ($this->blocklist->findByValue($v) !== null) {
                $skipped++;
                continue;
            }
            $created[] = $this->presentBlock($this->blocklist->find($this->addBlock((string)($in['type'] ?? ''), $v)) ?? []);
        }
        $n = count($created);
        $this->json([
            'data' => $created,
            'message' => $n === 0
                ? ($skipped > 0 ? 'All entries were already on your blocklist.' : 'No entries added.')
                : ($n === 1 ? '1 entry added to blocklist.' : "$n entries added to blocklist.") . ($skipped > 0 ? " $skipped already on blocklist." : ''),
            'skipped' => $skipped,
        ], 201);
    }

    private function blockDestroyBulk(): void
    {
        $ids = $this->inputIds($this->input()['ids'] ?? null);
        $found = array_values(array_filter($ids, fn(int $id): bool => $this->blocklist->find($id) !== null));
        if ($found === []) {
            throw ApiException::message(404, 'No blocklist entries found');
        }
        foreach ($found as $id) {
            $this->blocklist->delete($id);
        }
        $n = count($found);
        $this->json(['message' => ($n === 1 ? '1 entry' : "$n entries") . ' removed from blocklist.', 'ids' => array_map('strval', $found)]);
    }

    private function addBlock(string $type, string $value): int
    {
        $value = strtolower(trim($value));
        if (!in_array($type, ['email', 'domain'], true)) {
            throw ApiException::validation('type', 'The selected type is invalid.');
        }
        if (($type === 'email') !== str_contains($value, '@')) {
            throw ApiException::validation('value', $type === 'email' ? 'Please enter a valid email address.' : 'Please enter a valid domain.');
        }
        try {
            return $this->blocklist->add($value, t('Blocked via API'));
        } catch (\InvalidArgumentException $e) {
            throw ApiException::validation('value', $this->blocklist->findByValue($value) !== null ? 'This entry is already on your blocklist.' : $e->getMessage());
        }
    }

    private function findBlock(string $id): array
    {
        $b = $this->blocklist->find($this->intId($id));
        if ($b === null) {
            throw ApiException::message(404, 'Blocklist entry not found.');
        }
        return $b;
    }

    // ================================================================ presenters (shapes of addy.io's API resources)

    private function presentAccount(): array
    {
        $user = $this->user();
        $t = $this->db->one("SELECT COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) AS active,
                COALESCE(SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END), 0) AS inactive,
                COALESCE(SUM(CASE WHEN status = 'deleted' THEN 1 ELSE 0 END), 0) AS deleted,
                COALESCE(SUM(pinned), 0) AS pinned,
                COALESCE(SUM(emails_forwarded), 0) AS forwarded, COALESCE(SUM(emails_blocked), 0) AS blocked,
                COALESCE(SUM(emails_replied), 0) AS replied, COALESCE(SUM(emails_sent), 0) AS sent
            FROM aliases") ?? [];
        $s = $this->app->settings();
        return [
            'id' => (string)$user['id'],
            'username' => (string)$user['username'],
            'from_name' => null,
            'email_subject' => null,
            'banner_location' => in_array($s->get('banner_position'), ['top', 'bottom', 'off'], true) ? $s->get('banner_position') : 'top',
            'spam_warning_behaviour' => null,
            'bandwidth' => 0,
            'bandwidth_limit' => 0, // 0 = unlimited
            'username_count' => 0,
            'username_limit' => 0,
            'default_username_id' => (string)$user['id'],
            'default_recipient_id' => (string)($this->recipients->defaultId() ?? ''),
            'default_alias_domain' => $this->app->defaultDomain(),
            'default_alias_format' => $this->defaultFormat(),
            'alias_separator' => null,
            'custom_alias_random_characters' => false,
            'custom_alias_random_length' => 4,
            'custom_alias_random_charset' => 'alphanumeric',
            'webhook_secret' => null,
            'recipient_count' => (int)$this->db->value('SELECT COUNT(*) FROM recipients'),
            'active_domain_count' => count($this->app->domains()),
            'active_shared_domain_alias_count' => 0,
            'active_rule_count' => 0,
            'total_emails_forwarded' => (int)($t['forwarded'] ?? 0),
            'total_emails_blocked' => (int)($t['blocked'] ?? 0),
            'total_emails_replied' => (int)($t['replied'] ?? 0),
            'total_emails_sent' => (int)($t['sent'] ?? 0),
            'total_aliases' => (int)($t['total'] ?? 0),
            'total_active_aliases' => (int)($t['active'] ?? 0),
            'total_inactive_aliases' => (int)($t['inactive'] ?? 0),
            'total_pinned_aliases' => (int)($t['pinned'] ?? 0),
            'total_deleted_aliases' => (int)($t['deleted'] ?? 0),
            'created_at' => $this->ts($user['created_at']),
            'updated_at' => $this->ts($user['created_at']),
        ];
    }

    private function presentAlias(array $a): array
    {
        return $this->presentAliases([$a])[0];
    }

    /** Batch version: two queries for labels and recipients of all rows. */
    private function presentAliases(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $in = Database::placeholders(count($ids));
        $labels = [];
        foreach ($this->db->all("SELECT al.alias_id AS alias_ref, l.*, NULL AS alias_count FROM alias_label al JOIN labels l ON l.id = al.label_id WHERE al.alias_id IN ($in) ORDER BY l.name", $ids) as $l) {
            $labels[(int)$l['alias_ref']][] = $this->presentLabel($l);
        }
        $recipients = [];
        foreach ($this->db->all("SELECT ar.alias_id AS alias_ref, r.* FROM alias_recipient ar JOIN recipients r ON r.id = ar.recipient_id WHERE ar.alias_id IN ($in) ORDER BY r.email", $ids) as $r) {
            $recipients[(int)$r['alias_ref']][] = $this->presentRecipient($r, false);
        }
        $uid = $this->uid();
        return array_map(fn(array $a): array => [
            'id' => (string)$a['id'],
            'user_id' => $uid,
            'aliasable_id' => null,
            'aliasable_type' => null,
            'local_part' => (string)$a['local_part'],
            'extension' => null,
            'domain' => (string)$a['domain'],
            'email' => (string)$a['email'],
            'active' => $a['status'] === 'active',
            'pinned' => (int)($a['pinned'] ?? 0) === 1,
            'description' => $a['description'] !== null ? (string)$a['description'] : null,
            'from_name' => $a['from_name'] !== null ? (string)$a['from_name'] : null,
            'attached_recipients_only' => false,
            'emails_forwarded' => (int)$a['emails_forwarded'],
            'emails_blocked' => (int)$a['emails_blocked'],
            'emails_replied' => (int)$a['emails_replied'],
            'emails_sent' => (int)$a['emails_sent'],
            'recipients' => $recipients[(int)$a['id']] ?? [],
            'labels' => $labels[(int)$a['id']] ?? [],
            'last_forwarded' => $this->ts($a['last_forwarded_at']),
            'last_blocked' => $this->ts($a['last_blocked_at']),
            'last_replied' => $this->ts($a['last_replied_at']),
            'last_sent' => $this->ts($a['last_sent_at']),
            'created_at' => $this->ts($a['created_at']),
            'updated_at' => $this->ts($a['updated_at']),
            'deleted_at' => $a['status'] === 'deleted' ? $this->ts($a['deleted_at'] ?? $a['updated_at']) : null,
        ], $rows);
    }

    private function presentRecipient(array $r, bool $withCount = true): array
    {
        $out = [
            'id' => (string)$r['id'],
            'user_id' => $this->uid(),
            'email' => (string)$r['email'],
            'description' => $r['label'] !== null ? (string)$r['label'] : null,
            'can_reply_send' => (int)($r['can_reply_send'] ?? 1) === 1,
            'should_encrypt' => false,
            'inline_encryption' => false,
            'protected_headers' => false,
            'remove_pgp_keys' => false,
            'remove_pgp_signatures' => false,
            'fingerprint' => null,
            'active' => (int)($r['active'] ?? 1) === 1,
            'email_verified_at' => $this->ts($r['created_at']), // added by the admin = verified
            'aliases' => [],
            'created_at' => $this->ts($r['created_at']),
            'updated_at' => $this->ts($r['created_at']),
        ];
        if ($withCount) {
            $out['aliases_count'] = isset($r['alias_count'])
                ? (int)$r['alias_count']
                : (int)$this->db->value('SELECT COUNT(*) FROM alias_recipient WHERE recipient_id = ?', [(int)$r['id']]);
        }
        return $out;
    }

    private function presentLabel(array $l): array
    {
        $out = [
            'id' => (string)$l['id'],
            'user_id' => $this->uid(),
            'name' => (string)$l['name'],
            'colour' => (string)$l['color'],
            'created_at' => $this->ts($l['created_at']),
            'updated_at' => $this->ts($l['created_at']),
        ];
        if (isset($l['alias_count'])) {
            $out['aliases_count'] = (int)$l['alias_count'];
        }
        return $out;
    }

    private function presentDomain(string $domain): array
    {
        $s = $this->app->settings();
        $since = $this->ts($this->user()['created_at']);
        $regex = $s->get('catchall_regex');
        return [
            'id' => $this->domainId($domain),
            'user_id' => $this->uid(),
            'domain' => $domain,
            'description' => $s->json('domain_descriptions')[$domain] ?? null,
            'from_name' => null,
            'aliases' => [],
            'aliases_count' => (int)$this->db->value("SELECT COUNT(*) FROM aliases WHERE domain = ? AND status <> 'deleted'", [$domain]),
            'default_recipient' => null,
            'active' => true,
            'catch_all' => $s->bool('catchall_enabled'),
            'shared_with_family' => false,
            'default_attached_recipients_only' => false,
            'auto_create_regex' => $regex !== '' ? $regex : null,
            'domain_verified_at' => $since,
            'domain_mx_validated_at' => $since,
            'domain_sending_verified_at' => $since,
            'created_at' => $since,
            'updated_at' => $since,
        ];
    }

    private function presentBlock(array $b): array
    {
        return [
            'id' => (string)$b['id'],
            'user_id' => $this->uid(),
            'value' => (string)$b['value'],
            'type' => (string)$b['type'],
            'blocked' => (int)$b['hits'],
            'last_blocked' => $this->ts($b['last_hit_at']),
            'created_at' => $this->ts($b['created_at']),
            'updated_at' => $this->ts($b['last_hit_at'] ?: $b['created_at']),
        ];
    }

    private function presentFailed(array $e): array
    {
        $detail = trim((string)$e['detail']);
        $status = preg_match('/\b([245]\.\d{1,3}\.\d{1,3})\b/', $detail, $m) ? $m[1] : '';
        // sender = alias address → it was a reply/send, otherwise a forward
        $isReply = $e['alias_email'] !== null && Util::lower((string)$e['sender']) === Util::lower((string)$e['alias_email']);
        return [
            'id' => (string)$e['id'],
            'user_id' => $this->uid(),
            'recipient_id' => null,
            'recipient_email' => $e['recipient'],
            'alias_id' => $e['alias_id'] !== null ? (string)$e['alias_id'] : null,
            'alias_email' => $e['alias_email'],
            'alias_description' => $e['alias_description'],
            'bounce_type' => str_starts_with($status, '4.') ? 'soft' : 'hard',
            'remote_mta' => '',
            'sender' => $e['sender'],
            'destination' => $e['recipient'],
            'ir_dedupe_key' => null,
            'type' => 'outbound',
            'email_type' => $isReply ? 'R' : 'F',
            'email_type_text' => $isReply ? 'Reply' : 'Forward',
            'status' => $status,
            'code' => $detail,
            'is_stored' => false,
            'quarantined' => false,
            'resent' => false,
            'attempted_at' => $this->ts($e['created_at']),
            'created_at' => $this->ts($e['created_at']),
            'updated_at' => $this->ts($e['created_at']),
        ];
    }

    // ================================================================ pagination (Laravel/spatie json-api-paginate shape)

    /** @return array{0:int,1:int} page number and size */
    private function pageParams(int $default): array
    {
        $page = $this->arr($_GET['page'] ?? []);
        $size = (int)($page['size'] ?? $default);
        return [max(1, (int)($page['number'] ?? 1)), $size < 1 ? $default : min(100, $size)];
    }

    private function paginate(array $items, int $total, int $page, int $size): array
    {
        $last = max(1, (int)ceil($total / $size));
        $from = $items === [] ? null : ($page - 1) * $size + 1;
        $prev = $page > 1 ? $this->pageUrl(min($page - 1, $last)) : null;
        $next = $page < $last ? $this->pageUrl($page + 1) : null;
        $links = [['url' => $prev, 'label' => '&laquo; Previous', 'active' => false]];
        foreach ($this->pageWindow($page, $last) as $n) {
            $links[] = $n === null
                ? ['url' => null, 'label' => '...', 'active' => false]
                : ['url' => $this->pageUrl($n), 'label' => (string)$n, 'active' => $n === $page];
        }
        $links[] = ['url' => $next, 'label' => 'Next &raquo;', 'active' => false];
        return [
            'data' => array_values($items),
            'links' => ['first' => $this->pageUrl(1), 'last' => $this->pageUrl($last), 'prev' => $prev, 'next' => $next],
            'meta' => [
                'current_page' => $page,
                'from' => $from,
                'last_page' => $last,
                'links' => $links,
                'path' => $this->app->baseUrl() . $this->path,
                'per_page' => $size,
                'to' => $from === null ? null : $from + count($items) - 1,
                'total' => $total,
            ],
        ];
    }

    /** @return array<int, int|null> page numbers, null = "..." */
    private function pageWindow(int $page, int $last): array
    {
        if ($last <= 10) {
            return range(1, $last);
        }
        $pages = array_unique([1, 2, ...range(max(1, $page - 2), min($last, $page + 2)), $last - 1, $last]);
        sort($pages);
        $out = [];
        $prev = 0;
        foreach ($pages as $n) {
            if ($n - $prev > 1) {
                $out[] = null;
            }
            $out[] = $n;
            $prev = $n;
        }
        return $out;
    }

    private function pageUrl(int $n): string
    {
        $q = $_GET;
        $q['page'] = $this->arr($q['page'] ?? []);
        $q['page']['number'] = $n;
        return $this->app->baseUrl() . $this->path . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    // ================================================================ helpers

    private function user(): array
    {
        return $this->user ??= ($this->db->one('SELECT id, username, created_at FROM users ORDER BY id LIMIT 1')
            ?? ['id' => 1, 'username' => 'catchalias', 'created_at' => Util::now()]);
    }

    private function uid(): string
    {
        return (string)$this->user()['id'];
    }

    private function defaultFormat(): string
    {
        $f = $this->app->settings()->get('default_alias_format');
        return in_array($f, self::FORMATS, true) ? $f : 'random_characters';
    }

    /** Requests from the addy.io apps or browser extension (not from Bitwarden). */
    private function isAddyClient(): bool
    {
        return isset($_SERVER['HTTP_X_REQUESTED_FROM'])
            || preg_match('/addy|anonaddy|stjin/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? '')) === 1;
    }

    private function unsupported(string $message, mixed $unused = null): never
    {
        throw ApiException::message(422, $message);
    }

    private function noContent(mixed $unused = null): void
    {
        http_response_code(204);
    }

    private function ts(mixed $t): ?string
    {
        return $t === null || $t === '' || (int)$t <= 0 ? null : gmdate('Y-m-d H:i:s', (int)$t);
    }

    private function intId(string $id): int
    {
        return ctype_digit($id) && strlen($id) < 10 ? (int)$id : 0;
    }

    private function inputId(): string
    {
        return (string)($this->input()['id'] ?? '');
    }

    /** @return int[] */
    private function inputIds(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $ids = array_filter(array_map(fn($v): int => is_scalar($v) ? $this->intId((string)$v) : 0, $raw));
        return array_slice(array_values(array_unique($ids)), 0, 500);
    }

    private function arr(mixed $v): array
    {
        return is_array($v) ? $v : [];
    }

    private function input(): array
    {
        if ($this->body === null) {
            $data = json_decode((string)file_get_contents('php://input'), true);
            $this->body = is_array($data) ? $data : $_POST;
        }
        return $this->body;
    }

    private function bearer(): ?string
    {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($h === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strcasecmp($k, 'Authorization') === 0) {
                    $h = $v;
                }
            }
        }
        return preg_match('/^Bearer\s+(\S+)$/i', trim((string)$h), $m) ? $m[1] : null;
    }

    private function cors(): void
    {
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        $allowed = (array)($this->app->config['app']['cors_origins'] ?? ['*']);
        if (in_array('*', $allowed, true)) {
            header('Access-Control-Allow-Origin: *');
        } elseif ($origin !== '' && in_array($origin, $allowed, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
        }
        header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, X-Requested-With, X-Requested-From');
        header('Access-Control-Max-Age: 86400');
    }

    private function json(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function text(string $body, int $code): void
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo $body;
    }
}
