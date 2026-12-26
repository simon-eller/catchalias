<?php
declare(strict_types=1);

namespace Catchalias\Mail;

/**
 * Compact SPF check (RFC 7208) without macros. Used to send bounces
 * only to genuine (not forged) senders.
 */
final class Spf
{
    /** @var callable(string,string):array */
    private $resolver;
    private int $lookups = 0;
    private int $voidLookups = 0;
    /** @var array<string,string> */
    private array $cache = [];

    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver ?? [self::class, 'dnsLookup'];
    }

    /** @return array<int, mixed> TXT/A/AAAA → string[], MX → [prio, host][] */
    public static function dnsLookup(string $name, string $type): array
    {
        $map = ['TXT' => DNS_TXT, 'A' => DNS_A, 'AAAA' => DNS_AAAA, 'MX' => DNS_MX];
        $records = @dns_get_record($name, $map[$type]);
        if (!is_array($records)) {
            return [];
        }
        $out = [];
        foreach ($records as $r) {
            switch ($type) {
                case 'TXT':
                    $out[] = isset($r['entries']) ? implode('', $r['entries']) : (string)($r['txt'] ?? '');
                    break;
                case 'A':
                    $out[] = (string)$r['ip'];
                    break;
                case 'AAAA':
                    $out[] = (string)$r['ipv6'];
                    break;
                case 'MX':
                    $out[] = [(int)$r['pri'], (string)$r['target']];
                    break;
            }
        }
        return $out;
    }

    /** @return string pass|fail|softfail|neutral|none|permerror|temperror */
    public function check(string $ip, string $domain): string
    {
        $domain = strtolower(rtrim(trim($domain), '.'));
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || $domain === '' || !str_contains($domain, '.')) {
            return 'none';
        }
        $key = $ip . '|' . $domain;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $this->lookups = 0;
        $this->voidLookups = 0;
        try {
            $result = $this->evaluate($ip, $domain, 0);
        } catch (SpfResult $r) {
            $result = $r->result;
        }
        return $this->cache[$key] = $result;
    }

    private function evaluate(string $ip, string $domain, int $depth): string
    {
        if ($depth > 10) {
            throw new SpfResult('permerror');
        }
        $records = [];
        foreach ($this->resolve($domain, 'TXT') as $txt) {
            if (preg_match('/^v=spf1(\s|$)/i', trim((string)$txt))) {
                $records[] = trim((string)$txt);
            }
        }
        if ($records === []) {
            return 'none';
        }
        if (count($records) > 1) {
            throw new SpfResult('permerror');
        }
        $terms = preg_split('/\s+/', $records[0]) ?: [];
        array_shift($terms);
        $redirect = null;
        $results = ['+' => 'pass', '-' => 'fail', '~' => 'softfail', '?' => 'neutral'];

        foreach ($terms as $term) {
            if ($term === '') {
                continue;
            }
            if (preg_match('/^redirect=(.+)$/i', $term, $m)) {
                $redirect = $m[1];
                continue;
            }
            if (preg_match('/^[a-z][a-z0-9_.-]*=/i', $term)) {
                continue; // exp= etc.
            }
            $q = '+';
            if (isset($results[$term[0]])) {
                $q = $term[0];
                $term = substr($term, 1);
            }
            if ($this->matches($ip, $domain, $term, $depth)) {
                return $results[$q];
            }
        }
        if ($redirect !== null) {
            $this->count();
            $r = $this->evaluate($ip, $this->spec($redirect), $depth + 1);
            return $r === 'none' ? 'permerror' : $r;
        }
        return 'neutral';
    }

    private function matches(string $ip, string $domain, string $term, int $depth): bool
    {
        $lc = strtolower($term);
        if ($lc === 'all') {
            return true;
        }
        if (preg_match('/^include:(.+)$/i', $term, $m)) {
            $this->count();
            $r = $this->evaluate($ip, $this->spec($m[1]), $depth + 1);
            if ($r === 'pass') {
                return true;
            }
            if ($r === 'none' || $r === 'permerror') {
                throw new SpfResult('permerror');
            }
            if ($r === 'temperror') {
                throw new SpfResult('temperror');
            }
            return false;
        }
        if (preg_match('#^a(?::([^/]+))?(?:/(\d+))?(?://(\d+))?$#i', $term, $m)) {
            $this->count();
            $host = isset($m[1]) && $m[1] !== '' ? $this->spec($m[1]) : $domain;
            return $this->hostMatches($ip, $host, $m[2] ?? '', $m[3] ?? '');
        }
        if (preg_match('#^mx(?::([^/]+))?(?:/(\d+))?(?://(\d+))?$#i', $term, $m)) {
            $this->count();
            $host = isset($m[1]) && $m[1] !== '' ? $this->spec($m[1]) : $domain;
            $mxs = $this->resolve($host, 'MX');
            if (count($mxs) > 10) {
                throw new SpfResult('permerror');
            }
            foreach ($mxs as [, $target]) {
                if ($this->hostMatches($ip, (string)$target, $m[2] ?? '', $m[3] ?? '')) {
                    return true;
                }
            }
            return false;
        }
        if (preg_match('#^ip4:([0-9.]+)(?:/(\d+))?$#i', $term, $m)) {
            return self::cidrMatch($ip, $m[1], isset($m[2]) && $m[2] !== '' ? (int)$m[2] : 32);
        }
        if (preg_match('#^ip6:([0-9a-f:.]+)(?:/(\d+))?$#i', $term, $m)) {
            return self::cidrMatch($ip, $m[1], isset($m[2]) && $m[2] !== '' ? (int)$m[2] : 128);
        }
        if (preg_match('#^exists:(.+)$#i', $term, $m)) {
            $this->count();
            return $this->resolve($this->spec($m[1]), 'A') !== [];
        }
        if (preg_match('#^ptr(?::.*)?$#i', $term)) {
            $this->count();
            return false; // deprecated – intentionally not evaluated
        }
        throw new SpfResult('permerror');
    }

    private function hostMatches(string $ip, string $host, string $cidr4, string $cidr6): bool
    {
        $v6 = str_contains($ip, ':');
        $addrs = $this->resolve($host, $v6 ? 'AAAA' : 'A');
        $len = $v6 ? ($cidr6 !== '' ? (int)$cidr6 : 128) : ($cidr4 !== '' ? (int)$cidr4 : 32);
        foreach ($addrs as $a) {
            if (self::cidrMatch($ip, (string)$a, $len)) {
                return true;
            }
        }
        return false;
    }

    private function spec(string $s): string
    {
        if (str_contains($s, '%')) {
            throw new SpfResult('permerror'); // macros are not supported
        }
        return strtolower(rtrim($s, '.'));
    }

    private function count(): void
    {
        if (++$this->lookups > 10) {
            throw new SpfResult('permerror');
        }
    }

    private function resolve(string $name, string $type): array
    {
        $r = ($this->resolver)($name, $type);
        if ($r === [] && ++$this->voidLookups > 2) {
            throw new SpfResult('permerror');
        }
        return $r;
    }

    public static function cidrMatch(string $ip, string $net, int $bits): bool
    {
        $a = @inet_pton($ip);
        $b = @inet_pton($net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = max(0, min($bits, strlen($a) * 8));
        $bytes = intdiv($bits, 8);
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }
}

/** @internal */
final class SpfResult extends \Exception
{
    public function __construct(public readonly string $result)
    {
        parent::__construct($result);
    }
}
