<?php
declare(strict_types=1);

namespace Catchalias\Web;

use Catchalias\App;
use Catchalias\Store\Aliases;
use Catchalias\Store\Events;
use Catchalias\Store\Labels;
use Catchalias\Store\Tokens;
use Catchalias\Util;

/**
 * addy.io-compatible REST API (subset). Lets Bitwarden/Vaultwarden
 * ("Forwarded email alias" → addy.io, self-hosted server URL) create aliases.
 */
final class Api
{
    private Aliases $aliases;

    public function __construct(private App $app)
    {
        $this->aliases = new Aliases($app->db());
    }

    public function handle(string $method, string $path): void
    {
        $this->cors();
        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }
        $token = $this->bearer();
        if ($token === null || (new Tokens($this->app->db()))->verify($token) === null) {
            $this->json(['message' => 'Unauthenticated.'], 401);
            return;
        }
        $sub = substr($path, strlen('/api/v1'));
        try {
            match (true) {
                $sub === '/aliases' && $method === 'POST' => $this->create(),
                $sub === '/aliases' && $method === 'GET' => $this->index(),
                (bool)preg_match('#^/aliases/(\d+)$#', $sub, $m) && $method === 'GET' => $this->show((int)$m[1]),
                (bool)preg_match('#^/aliases/(\d+)$#', $sub, $m) && $method === 'PATCH' => $this->update((int)$m[1]),
                (bool)preg_match('#^/aliases/(\d+)$#', $sub, $m) && $method === 'DELETE' => $this->setStatus((int)$m[1], 'deleted', 204),
                (bool)preg_match('#^/aliases/(\d+)/restore$#', $sub, $m) && in_array($method, ['PATCH', 'POST'], true) => $this->setStatus((int)$m[1], 'active', 200),
                $sub === '/active-aliases' && $method === 'POST' => $this->setStatus((int)($this->input()['id'] ?? 0), 'active', 200),
                (bool)preg_match('#^/active-aliases/(\d+)$#', $sub, $m) && $method === 'DELETE' => $this->setStatus((int)$m[1], 'inactive', 204),
                $sub === '/account-details' && $method === 'GET' => $this->account(),
                $sub === '/domain-options' && $method === 'GET' => $this->domainOptions(),
                default => $this->json(['message' => 'Not Found.'], 404),
            };
        } catch (\InvalidArgumentException $e) {
            $this->json(['message' => $e->getMessage(), 'errors' => ['alias' => [$e->getMessage()]]], 422);
        }
    }

    private function create(): void
    {
        $in = $this->input();
        $events = new Events($this->app->db());
        if ($events->countSince('created', time() - 3600, null, 'api') >= 200) {
            $this->json(['message' => 'Too Many Attempts.'], 429);
            return;
        }
        $domain = strtolower(trim((string)($in['domain'] ?? '')));
        if ($domain === '' || $domain === 'anonaddy.me' || $domain === 'addy.io') {
            $domain = $this->app->defaultDomain();
        }
        $format = (string)($in['format'] ?? '');
        if (!in_array($format, ['random_characters', 'random_words', 'uuid', 'custom'], true)) {
            $format = $this->app->settings()->get('default_alias_format');
        }
        $description = trim((string)($in['description'] ?? ''));
        $alias = $this->app->generator()->create($domain, $format, (string)($in['local_part'] ?? ''), [
            'description' => $description !== '' ? Util::truncate($description, 1000) : null,
            'created_via' => 'api',
        ]);
        $label = trim($this->app->settings()->get('api_label'));
        if ($label !== '') {
            $this->aliases->addLabel((int)$alias['id'], (new Labels($this->app->db()))->ensure($label));
        }
        if (!empty($in['recipient_ids']) && is_array($in['recipient_ids'])) {
            $this->aliases->setRecipients((int)$alias['id'], array_map('intval', $in['recipient_ids']));
        }
        $events->log('created', (int)$alias['id'], 'api', $alias['email'], null, $description !== '' ? t('Created via API: {description}', ['description' => $description]) : t('Created via API'));
        $this->json(['data' => $this->present($this->aliases->find((int)$alias['id']) ?? $alias)], 201);
    }

    private function index(): void
    {
        $q = $_GET;
        $filter = is_array($q['filter'] ?? null) ? $q['filter'] : [];
        $page = is_array($q['page'] ?? null) ? $q['page'] : [];
        $status = match ((string)($filter['active'] ?? '')) {
            'true' => 'active',
            'false' => 'inactive',
            default => ((string)($filter['deleted'] ?? '') === 'only' ? 'deleted' : ((string)($filter['deleted'] ?? '') === 'with' ? 'all' : '')),
        };
        $size = max(1, min(100, (int)($page['size'] ?? 25)));
        $num = max(1, (int)($page['number'] ?? 1));
        $r = $this->aliases->search(['q' => (string)($filter['search'] ?? ''), 'status' => $status], $num, $size);
        $this->json([
            'data' => array_map([$this, 'present'], $r['rows']),
            'meta' => ['current_page' => $num, 'per_page' => $size, 'total' => $r['total'], 'last_page' => (int)max(1, ceil($r['total'] / $size))],
        ]);
    }

    private function show(int $id): void
    {
        $a = $this->aliases->find($id);
        $a === null ? $this->json(['message' => 'Not Found.'], 404) : $this->json(['data' => $this->present($a)]);
    }

    private function update(int $id): void
    {
        if ($this->aliases->find($id) === null) {
            $this->json(['message' => 'Not Found.'], 404);
            return;
        }
        $in = $this->input();
        $data = [];
        foreach (['description', 'from_name'] as $k) {
            if (array_key_exists($k, $in)) {
                $data[$k] = $in[$k] === null ? null : Util::truncate(trim((string)$in[$k]), $k === 'from_name' ? 190 : 1000);
            }
        }
        $this->aliases->update($id, $data);
        $this->show($id);
    }

    private function setStatus(int $id, string $status, int $code): void
    {
        if ($this->aliases->find($id) === null) {
            $this->json(['message' => 'Not Found.'], 404);
            return;
        }
        $this->aliases->setStatus($id, $status);
        if ($code === 204) {
            http_response_code(204);
            return;
        }
        $this->json(['data' => $this->present($this->aliases->find($id) ?? [])]);
    }

    private function account(): void
    {
        $user = $this->app->db()->one('SELECT id, username, created_at FROM users ORDER BY id LIMIT 1') ?? [];
        $this->json(['data' => [
            'id' => (string)($user['id'] ?? '1'),
            'username' => (string)($user['username'] ?? 'catchalias'),
            'subscription' => 'pro',
            'default_alias_domain' => $this->app->defaultDomain(),
            'default_alias_format' => $this->app->settings()->get('default_alias_format'),
            'active_domain_count' => count($this->app->domains()),
            'created_at' => date('Y-m-d H:i:s', (int)($user['created_at'] ?? time())),
        ]]);
    }

    private function domainOptions(): void
    {
        $this->json([
            'data' => $this->app->domains(),
            'defaultAliasDomain' => $this->app->defaultDomain(),
            'defaultAliasFormat' => $this->app->settings()->get('default_alias_format'),
        ]);
    }

    private function present(array $a): array
    {
        $labels = $this->aliases->withLabels([$a])[0]['labels'] ?? [];
        $ts = static fn($t): ?string => $t ? date('Y-m-d H:i:s', (int)$t) : null;
        return [
            'id' => (string)$a['id'],
            'local_part' => $a['local_part'],
            'domain' => $a['domain'],
            'email' => $a['email'],
            'description' => $a['description'],
            'from_name' => $a['from_name'],
            'active' => $a['status'] === 'active',
            'emails_forwarded' => (int)$a['emails_forwarded'],
            'emails_blocked' => (int)$a['emails_blocked'],
            'emails_replied' => (int)$a['emails_replied'],
            'emails_sent' => (int)$a['emails_sent'],
            'labels' => array_map(static fn(array $l): string => (string)$l['name'], $labels),
            'created_at' => $ts($a['created_at']),
            'updated_at' => $ts($a['updated_at']),
            'deleted_at' => $ts($a['deleted_at']),
        ];
    }

    private function input(): array
    {
        $raw = (string)file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (is_array($data)) {
            return $data;
        }
        return $_POST;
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
        if (preg_match('/^Bearer\s+(\S+)$/i', trim((string)$h), $m)) {
            return $m[1];
        }
        return null;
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
        header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, X-Requested-With');
        header('Access-Control-Max-Age: 86400');
    }

    private function json(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
