<?php
declare(strict_types=1);

namespace Catchalias\Mail;

/** Info banner in forwarded mails (removed again when replying). */
final class Banner
{
    public const MARK = '[Catchalias]';
    private const START = '<!--catchalias-banner-->';
    private const END = '<!--/catchalias-banner-->';

    /**
     * @param array{alias:string,sender:string,manage_url:?string,trackers:int,tracker_hosts:string[],warning:?string,cc:?string} $i
     */
    public static function html(array $i): string
    {
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lines = [];
        if (!empty($i['warning'])) {
            $lines[] = '<span style="color:#b91c1c;font-weight:bold">⚠ ' . $e($i['warning']) . '</span>';
        }
        $l = self::MARK . ' ' . t('To {alias} from {sender}', ['alias' => '<b>' . $e($i['alias']) . '</b>', 'sender' => '<b>' . $e($i['sender']) . '</b>']);
        if (!empty($i['manage_url'])) {
            $l .= ' · <a href="' . $e($i['manage_url']) . '" style="color:#2563eb">' . $e(t('Manage alias')) . '</a>';
        }
        $lines[] = $l;
        if (!empty($i['cc'])) {
            $lines[] = 'Cc: ' . $e($i['cc']);
        }
        if ($i['trackers'] > 0) {
            $lines[] = $e(self::trackerText($i['trackers'], $i['tracker_hosts']));
        }
        return self::START . '<div style="font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;color:#475569;'
            . 'background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;padding:6px 10px;margin:0 0 12px 0">'
            . implode('<br>', $lines) . '</div>' . self::END;
    }

    /** @param array{alias:string,sender:string,manage_url:?string,trackers:int,tracker_hosts:string[],warning:?string,cc:?string} $i */
    public static function text(array $i): string
    {
        $lines = [];
        if (!empty($i['warning'])) {
            $lines[] = self::MARK . ' ⚠ ' . $i['warning'];
        }
        $lines[] = self::MARK . ' ' . t('To {alias} from {sender}', ['alias' => $i['alias'], 'sender' => $i['sender']]);
        if (!empty($i['cc'])) {
            $lines[] = self::MARK . ' Cc: ' . $i['cc'];
        }
        if ($i['trackers'] > 0) {
            $lines[] = self::MARK . ' ' . self::trackerText($i['trackers'], $i['tracker_hosts']);
        }
        if (!empty($i['manage_url'])) {
            $lines[] = self::MARK . ' ' . t('Manage: {url}', ['url' => $i['manage_url']]);
        }
        return implode("\r\n", $lines) . "\r\n\r\n";
    }

    private static function trackerText(int $n, array $hosts): string
    {
        $t = $n === 1 ? t('1 tracking pixel removed') : t('{n} tracking pixels removed', ['n' => $n]);
        if ($hosts !== []) {
            $t .= ' (' . implode(', ', array_slice($hosts, 0, 5)) . (count($hosts) > 5 ? ', …' : '') . ')';
        }
        return $t;
    }

    public static function insertHtml(string $html, string $banner, string $position): string
    {
        if ($position === 'bottom') {
            if (preg_match('/<\/body\s*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
                return substr($html, 0, $m[0][1]) . $banner . substr($html, $m[0][1]);
            }
            return $html . $banner;
        }
        if (preg_match('/<body\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1] + strlen($m[0][0]);
            return substr($html, 0, $pos) . $banner . substr($html, $pos);
        }
        return $banner . $html;
    }

    public static function insertText(string $text, string $banner, string $position): string
    {
        if ($position === 'bottom') {
            return rtrim($text, "\r\n") . "\r\n\r\n" . rtrim($banner) . "\r\n";
        }
        return $banner . $text;
    }

    /** Removes banners (also quoted ones) from the HTML of a reply. */
    public static function stripHtml(string $html): string
    {
        $html = preg_replace('/' . preg_quote(self::START, '/') . '.*?' . preg_quote(self::END, '/') . '/s', '', $html) ?? $html;
        // fallback if the mail client removed comments: banner <div> without nested <div>
        $mark = preg_quote(self::MARK, '/');
        return preg_replace('/<div\b[^>]*>(?:(?!<div\b|<\/div>).)*?' . $mark . '(?:(?!<div\b).)*?<\/div>/is', '', $html) ?? $html;
    }

    /** Removes banner lines (also with "> " quote prefix) from text. */
    public static function stripText(string $text): string
    {
        $mark = preg_quote(self::MARK, '/');
        $text = preg_replace('/^(?:>\s?)*\s*' . $mark . '.*(?:\r?\n|$)/m', '', $text) ?? $text;
        return $text;
    }
}
