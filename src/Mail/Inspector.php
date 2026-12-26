<?php
declare(strict_types=1);

namespace Catchalias\Mail;

/** Reads delivery information from an incoming message. */
final class Inspector
{
    /**
     * Original recipient addresses on the alias domains.
     * Prefers envelope headers (X-Original-To, Received "for"), then To/Cc.
     *
     * @param string[] $domains
     * @param string[] $exclude
     * @return string[]
     */
    public static function targets(MimePart $m, array $domains, array $exclude = []): array
    {
        $domains = array_map('strtolower', $domains);
        $exclude = array_map('strtolower', $exclude);
        $filter = static function (array $emails) use ($domains, $exclude): array {
            $out = [];
            foreach ($emails as $e) {
                $e = Address::normalize($e);
                if ($e === '' || in_array($e, $exclude, true)) {
                    continue;
                }
                if (in_array(Address::domain($e), $domains, true) && !in_array($e, $out, true)) {
                    $out[] = $e;
                }
            }
            return $out;
        };

        $envelope = [];
        foreach (['X-Original-To', 'Envelope-To', 'X-Envelope-To', 'X-Delivered-To', 'Delivered-To', 'X-Rcpt-To'] as $h) {
            foreach ($m->headerAll($h) as $v) {
                foreach (Address::parseList($v) as $a) {
                    $envelope[] = $a['email'];
                }
                if (!str_contains($v, '<') && str_contains($v, '@')) {
                    $envelope[] = trim($v);
                }
            }
        }
        foreach ($m->headerAll('Received') as $r) {
            if (preg_match_all('/\bfor\s+<?([^\s<>;]+@[^\s<>;]+?)>?\s*[;(]/i', $r . ';', $mm)) {
                foreach ($mm[1] as $e) {
                    $envelope[] = $e;
                }
            }
        }
        $found = $filter($envelope);
        if ($found !== []) {
            return $found;
        }
        $visible = [];
        foreach (['To', 'Cc', 'Resent-To', 'Resent-Cc'] as $h) {
            foreach ($m->headerAll($h) as $v) {
                foreach (Address::parseList($v) as $a) {
                    $visible[] = $a['email'];
                }
            }
        }
        return $filter($visible);
    }

    /**
     * IP of the delivering server, taken from the topmost external Received
     * header written by our own mail server.
     */
    public static function clientIp(MimePart $m, string $mxSuffix = ''): ?string
    {
        $mxSuffix = strtolower(ltrim(trim($mxSuffix), '.'));
        foreach ($m->headerAll('Received') as $r) {
            if (!preg_match('/^\s*from\s+(.*?)\s+by\s+([^\s;()]+)/is', $r, $mm)) {
                continue;
            }
            $from = $mm[1];
            $by = strtolower($mm[2]);
            if ($mxSuffix !== '' && !self::endsWithDomain($by, $mxSuffix)) {
                continue;
            }
            if (!preg_match('/\[(?:IPv6:)?([0-9a-fA-F:.]+)\]/', $from, $im)) {
                continue;
            }
            $ip = $im[1];
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                continue; // internal hops (amavis, localhost, …)
            }
            $fromHosts = strtolower($from);
            if ($mxSuffix !== '' && preg_match('/^([^\s(]+)(?:\s*\(([^\s\[]+))?/', $fromHosts, $hm)) {
                $rdns = $hm[2] ?? $hm[1];
                if (self::endsWithDomain($rdns, $mxSuffix)) {
                    continue; // relay inside the hosting provider → next header
                }
            }
            return $ip;
        }
        return null;
    }

    private static function endsWithDomain(string $host, string $suffix): bool
    {
        $host = rtrim($host, '.');
        return $host === $suffix || str_ends_with($host, '.' . $suffix);
    }

    /**
     * Results from the topmost Authentication-Results header if it comes
     * from the configured (trusted) authserv-id.
     * @return array{spf?:string,dkim?:string,dmarc?:string,raw?:string}
     */
    public static function authResults(MimePart $m, string $authservId): array
    {
        $authservId = strtolower(trim($authservId));
        if ($authservId === '') {
            return [];
        }
        $first = $m->headerAll('Authentication-Results')[0] ?? null;
        if ($first === null) {
            return [];
        }
        $id = strtolower(trim((string)strtok($first, ';')));
        $id = trim((string)preg_replace('/\s+\d+$/', '', $id));
        if ($id !== $authservId) {
            return [];
        }
        $out = ['raw' => $first];
        foreach (['spf', 'dkim', 'dmarc'] as $method) {
            if (preg_match('/\b' . $method . '\s*=\s*([a-z]+)/i', $first, $mm)) {
                $out[$method] = strtolower($mm[1]);
            }
        }
        return $out;
    }

    /** Envelope sender (Return-Path), '' for the null sender. */
    public static function envelopeSender(MimePart $m): string
    {
        $rp = $m->header('Return-Path');
        if ($rp === null) {
            return '';
        }
        if (preg_match('/<([^>]*)>/', $rp, $mm)) {
            return Address::normalize($mm[1]);
        }
        return Address::normalize($rp);
    }

    /** Delivery status notification (bounce)? */
    public static function isBounce(MimePart $m): bool
    {
        if ($m->contentType() === 'multipart/report'
            && strtolower((string)$m->param('Content-Type', 'report-type')) === 'delivery-status') {
            return true;
        }
        $from = strtolower($m->header('From') ?? '');
        $rp = $m->header('Return-Path');
        return ($rp !== null && trim($rp) === '<>')
            && (str_contains($from, 'mailer-daemon') || str_contains($from, 'postmaster'));
    }

    public static function isAutoSubmitted(MimePart $m): bool
    {
        $as = strtolower(trim((string)$m->header('Auto-Submitted')));
        return $as !== '' && $as !== 'no';
    }

    /** Spam flag set by the hosting provider (SpamAssassin/Rspamd). */
    public static function isSpam(MimePart $m): bool
    {
        if (preg_match('/^\s*yes\b/i', (string)$m->header('X-Spam-Flag'))) {
            return true;
        }
        if (preg_match('/^\s*yes\b/i', (string)$m->header('X-Spam-Status'))) {
            return true;
        }
        return preg_match('/^\s*yes\b/i', (string)$m->header('X-Spam')) === 1;
    }

    /** Failed recipients from a DSN. @return list<array{recipient:string,status:string,diagnostic:string}> */
    public static function dsnFailures(MimePart $m): array
    {
        $out = [];
        foreach ($m->parts() as $p) {
            if ($p->contentType() !== 'message/delivery-status') {
                continue;
            }
            $text = $p->decodedBody();
            foreach (preg_split("/\r\n\r\n/", $text) ?: [] as $block) {
                if (!preg_match('/^Final-Recipient:\s*[^;]*;\s*(\S+)/mi', $block, $fr)) {
                    continue;
                }
                preg_match('/^Status:\s*(\S+)/mi', $block, $st);
                preg_match('/^Diagnostic-Code:\s*(.+(?:\r\n[ \t].+)*)/mi', $block, $dc);
                $out[] = [
                    'recipient' => Address::normalize($fr[1]),
                    'status' => $st[1] ?? '',
                    'diagnostic' => trim(preg_replace('/\s+/', ' ', $dc[1] ?? '') ?? ''),
                ];
            }
        }
        return $out;
    }
}
