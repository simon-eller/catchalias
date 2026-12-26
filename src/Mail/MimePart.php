<?php
declare(strict_types=1);

namespace Catchalias\Mail;

/**
 * Lossless MIME parser: unchanged parts are written back byte for byte,
 * only modified text parts are re-encoded.
 */
final class MimePart
{
    /** @var list<array{0:string,1:string}> [name, raw line(s) incl. folding, without trailing CRLF] */
    private array $headers = [];
    private string $body = '';
    /** @var MimePart[]|null */
    private ?array $parts = null;
    private string $preamble = '';
    /** @var string[] raw delimiter before part i */
    private array $delims = [];
    private ?string $closeDelim = null;
    private string $epilogue = '';
    private bool $separator = true;

    public static function parse(string $raw, int $depth = 0): self
    {
        if ($depth === 0) {
            $raw = preg_replace("/\r?\n/", "\r\n", $raw) ?? $raw;
        }
        $p = new self();
        if (str_starts_with($raw, "\r\n")) {
            $headerBlock = '';
            $p->body = substr($raw, 2);
        } else {
            $pos = strpos($raw, "\r\n\r\n");
            if ($pos === false) {
                $headerBlock = rtrim($raw, "\r\n");
                $p->separator = false;
            } else {
                $headerBlock = substr($raw, 0, $pos);
                $p->body = substr($raw, $pos + 4);
            }
        }
        if ($headerBlock !== '') {
            foreach (explode("\r\n", $headerBlock) as $line) {
                if ($p->headers !== [] && $line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
                    $p->headers[array_key_last($p->headers)][1] .= "\r\n" . $line;
                    continue;
                }
                $colon = strpos($line, ':');
                $p->headers[] = [$colon === false ? '' : rtrim(substr($line, 0, $colon)), $line];
            }
        }
        if ($depth < 25 && str_starts_with($p->contentType(), 'multipart/')) {
            $boundary = $p->param('content-type', 'boundary');
            if ($boundary !== null && $boundary !== '') {
                $p->splitMultipart($boundary, $depth);
            }
        }
        return $p;
    }

    private function splitMultipart(string $boundary, int $depth): void
    {
        $pattern = '/(?:\A|\r\n)--' . preg_quote($boundary, '/') . '(--)?[ \t]*(?=\r\n|\z)/';
        if (!preg_match_all($pattern, $this->body, $ms, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return;
        }
        $body = $this->body;
        $parts = [];
        $delims = [];
        $close = null;
        $epilogue = '';
        $count = count($ms);
        for ($i = 0; $i < $count; $i++) {
            [$text, $offset] = $ms[$i][0];
            $end = $offset + strlen($text);
            $isClose = isset($ms[$i][1]) && $ms[$i][1][1] !== -1 && $ms[$i][1][0] === '--';
            if ($isClose) {
                $close = $text;
                $epilogue = substr($body, $end);
                break;
            }
            $start = $end;
            $nl = '';
            if (substr($body, $start, 2) === "\r\n") {
                $start += 2;
                $nl = "\r\n";
            }
            $next = $i + 1 < $count ? $ms[$i + 1][0][1] : strlen($body);
            $delims[] = $text . $nl;
            $parts[] = self::parse(substr($body, $start, max(0, $next - $start)), $depth + 1);
        }
        if ($parts === []) {
            return;
        }
        $this->preamble = substr($body, 0, $ms[0][0][1]);
        $this->parts = $parts;
        $this->delims = $delims;
        $this->closeDelim = $close;
        $this->epilogue = $epilogue;
        $this->body = '';
    }

    public function toString(): string
    {
        $h = '';
        foreach ($this->headers as [, $line]) {
            $h .= $line . "\r\n";
        }
        $body = $this->parts === null ? $this->body : $this->multipartBody();
        if ($this->headers === []) {
            return "\r\n" . $body;
        }
        if (!$this->separator && $body === '') {
            return $h;
        }
        return $h . "\r\n" . $body;
    }

    private function multipartBody(): string
    {
        $out = $this->preamble;
        foreach ($this->parts as $i => $part) {
            $out .= $this->delims[$i] . $part->toString();
        }
        if ($this->closeDelim !== null) {
            $out .= $this->closeDelim . $this->epilogue;
        }
        return $out;
    }

    // ---------------------------------------------------------------- Header

    /** First header value (unfolded, not decoded). */
    public function header(string $name): ?string
    {
        foreach ($this->headers as [$n, $line]) {
            if (strcasecmp($n, $name) === 0) {
                return self::valueOf($line);
            }
        }
        return null;
    }

    /** @return string[] */
    public function headerAll(string $name): array
    {
        $out = [];
        foreach ($this->headers as [$n, $line]) {
            if (strcasecmp($n, $name) === 0) {
                $out[] = self::valueOf($line);
            }
        }
        return $out;
    }

    public function decodedHeader(string $name): string
    {
        $v = $this->header($name);
        return $v === null ? '' : Header::decode($v);
    }

    public function hasHeader(string $name): bool
    {
        return $this->header($name) !== null;
    }

    public function removeHeader(string ...$names): void
    {
        $this->headers = array_values(array_filter($this->headers, static function (array $h) use ($names): bool {
            foreach ($names as $name) {
                if (str_ends_with($name, '*') ? stripos($h[0], substr($name, 0, -1)) === 0 : strcasecmp($h[0], $name) === 0) {
                    return false;
                }
            }
            return true;
        }));
    }

    /** Sets a header (ASCII value, gets folded). Replaces the first occurrence in place. */
    public function setHeader(string $name, string $value): void
    {
        $line = Header::fold($name, $value);
        $done = false;
        $new = [];
        foreach ($this->headers as $h) {
            if (strcasecmp($h[0], $name) === 0) {
                if (!$done) {
                    $new[] = [$name, $line];
                    $done = true;
                }
                continue;
            }
            $new[] = $h;
        }
        if (!$done) {
            $new[] = [$name, $line];
        }
        $this->headers = $new;
    }

    public function addHeader(string $name, string $value, bool $top = false): void
    {
        $entry = [$name, Header::fold($name, $value)];
        if ($top) {
            array_unshift($this->headers, $entry);
        } else {
            $this->headers[] = $entry;
        }
    }

    /** Renames a header and keeps the raw value (e.g. To → X-Catchalias-Original-To). */
    public function renameHeader(string $from, string $to): void
    {
        foreach ($this->headers as $i => [$n, $line]) {
            if (strcasecmp($n, $from) === 0) {
                $this->headers[$i] = [$to, $to . ':' . substr($line, strpos($line, ':') + 1)];
            }
        }
    }

    /** @return string raw header block (for DSN text/rfc822-headers) */
    public function rawHeaders(): string
    {
        $h = '';
        foreach ($this->headers as [, $line]) {
            $h .= $line . "\r\n";
        }
        return $h;
    }

    /** @return list<array{0:string,1:string}> */
    public function headerList(): array
    {
        return array_map(static fn(array $h): array => [$h[0], self::valueOf($h[1])], $this->headers);
    }

    private static function valueOf(string $line): string
    {
        $pos = strpos($line, ':');
        $v = $pos === false ? $line : substr($line, $pos + 1);
        return trim(preg_replace('/\r\n(?=[ \t])/', '', $v) ?? $v);
    }

    // ----------------------------------------------------------------- Inhalt

    public function contentType(): string
    {
        $ct = $this->header('Content-Type');
        if ($ct === null || trim($ct) === '') {
            return 'text/plain';
        }
        [$main] = Header::parseParams($ct);
        return $main !== '' && str_contains($main, '/') ? $main : 'text/plain';
    }

    public function param(string $header, string $param): ?string
    {
        $v = $this->header($header);
        if ($v === null) {
            return null;
        }
        [, $params] = Header::parseParams($v);
        return $params[strtolower($param)] ?? null;
    }

    public function isMultipart(): bool
    {
        return $this->parts !== null;
    }

    /** @return MimePart[] */
    public function parts(): array
    {
        return $this->parts ?? [];
    }

    public function rawBody(): string
    {
        return $this->parts === null ? $this->body : $this->multipartBody();
    }

    public function isAttachment(): bool
    {
        $cd = strtolower(trim((string)$this->header('Content-Disposition')));
        if (str_starts_with($cd, 'attachment')) {
            return true;
        }
        if (str_starts_with($cd, 'inline')) {
            return false;
        }
        // without disposition: a file name indicates an attachment
        return $this->param('Content-Type', 'name') !== null;
    }

    public function decodedBody(): string
    {
        $cte = strtolower(trim((string)$this->header('Content-Transfer-Encoding')));
        return match ($cte) {
            'base64' => (string)base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $this->body) ?? '', false),
            'quoted-printable' => quoted_printable_decode($this->body),
            default => $this->body,
        };
    }

    /** Text as UTF-8. */
    public function text(): string
    {
        return Charset::toUtf8($this->decodedBody(), $this->param('Content-Type', 'charset'));
    }

    /** Replaces the text content (UTF-8) and re-encodes it as quoted-printable. */
    public function setText(string $utf8): void
    {
        $utf8 = preg_replace("/\r?\n/", "\r\n", mb_scrub($utf8, 'UTF-8')) ?? $utf8;
        $ct = $this->header('Content-Type') ?? 'text/plain';
        [$main, $params] = Header::parseParams($ct);
        if ($main === '' || !str_contains($main, '/')) {
            $main = 'text/plain';
        }
        $params['charset'] = 'utf-8';
        $value = $main;
        foreach ($params as $k => $v) {
            $value .= '; ' . $k . '=' . (preg_match('/^[A-Za-z0-9._-]+$/', $v) ? $v : '"' . addcslashes($v, '"\\') . '"');
        }
        $this->setHeader('Content-Type', $value);
        $this->setHeader('Content-Transfer-Encoding', 'quoted-printable');
        $this->body = quoted_printable_encode($utf8);
    }

    /**
     * Text parts of the main content (no attachments, no signed/encrypted parts).
     * @return MimePart[]
     */
    public function textParts(): array
    {
        $out = [];
        $this->collectText($out);
        return $out;
    }

    private function collectText(array &$out): void
    {
        $ct = $this->contentType();
        if ($ct === 'multipart/signed' || $ct === 'multipart/encrypted' || $ct === 'application/pkcs7-mime') {
            return;
        }
        if ($this->parts !== null) {
            foreach ($this->parts as $p) {
                $p->collectText($out);
            }
            return;
        }
        if (($ct === 'text/plain' || $ct === 'text/html') && !$this->isAttachment()) {
            $out[] = $this;
        }
    }

    /** True if the content is signed/encrypted and must not be modified. */
    public function isProtected(): bool
    {
        $ct = $this->contentType();
        if ($ct === 'multipart/signed' || $ct === 'multipart/encrypted' || $ct === 'application/pkcs7-mime') {
            return true;
        }
        foreach ($this->parts() as $p) {
            if ($p->isProtected()) {
                return true;
            }
        }
        return false;
    }
}
