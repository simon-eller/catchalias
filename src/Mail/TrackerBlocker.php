<?php
declare(strict_types=1);

namespace Catchalias\Mail;

/**
 * Removes tracking pixels from HTML – similar to addy.io: images from
 * known tracker hosts as well as tiny (≤ 2×2 px) or hidden images.
 * Normal images (photos, logos, social icons) are kept.
 */
final class TrackerBlocker
{
    /** host suffix => path regex (null = every path on this host is a tracker) */
    private const HOSTS = [
        'list-manage.com' => '#/track/open#i',          // Mailchimp
        'mandrillapp.com' => '#/track/open#i',          // Mandrill
        'sendgrid.net' => '#/wf/open#i',                // SendGrid
        'awstrack.me' => '#^/I0/#',                     // Amazon SES
        'mjt.lu' => '#^/oo/#',                          // Mailjet
        'rs6.net' => '#/on\.jsp#i',                     // Constant Contact
        'exct.net' => '#/open\.aspx#i',                 // Salesforce Marketing Cloud
        'pstmrk.it' => '#/open#i',                      // Postmark
        'cmail19.com' => '#^/t/#',                      // Campaign Monitor
        'cmail20.com' => '#^/t/#',
        'createsend1.com' => '#^/t/#',
        'activehosted.com' => '#/lt\.php#i',            // ActiveCampaign
        'customer.io' => '#/e/o/#',                     // Customer.io
        'via.intercom.io' => '#^/o/#',                  // Intercom
        'spgo.io' => '#^/q/#',                          // SparkPost
        'substack.com' => '#^/o/#',                     // Substack
        'mktoweb.com' => '#/trk#i',                     // Marketo
        'mktdns.com' => '#/trk#i',
        'eloqua.com' => '#/e/FooterImages/#i',          // Oracle Eloqua
        'en25.com' => '#/e/FooterImages/#i',
        'google-analytics.com' => '#/collect#i',
        'facebook.com' => '#email_open_log_pic#i',
        'linkedin.com' => '#/emimp/#i',
        'rover.ebay.com' => '#/roveropen/#i',
        't.paypal.com' => null,
        't.hubspotemail.net' => null,                   // HubSpot
        't.hubspotfree.net' => null,
        'track.hubspot.com' => null,
        'trk.klclick.com' => null,                      // Klaviyo
        'trk.klclick1.com' => null,
        'trk.klclick2.com' => null,
        'mailtrack.io' => null,
        'mailtrack.com' => null,
        't.yesware.com' => null,
        'mailfoogae.appspot.com' => null,               // Streak
        'r.superhuman.com' => null,
        'track.mixmax.com' => null,
        'emltrk.com' => null,                           // Litmus
        'bl-1.com' => null,                             // Bananatag
        'pi.pardot.com' => null,
        'getnotify.com' => null,
        'mailbutler.io' => '#/tracking/#i',
        'sendibt3.com' => '#/tr/op/#i',                 // Brevo
        'sendibt2.com' => '#/tr/op/#i',
        'brevo.net' => '#/tr/op/#i',
    ];

    /** Path patterns used on arbitrary (custom) tracking domains of senders. */
    private const PATHS = [
        '#/track/open(?:\.php)?(?:[/?]|$)#i',
        '#/wf/open(?:[/?]|$)#i',
        '#/tr/op/#i',
        '#/e/o/[a-z0-9]#i',
        '#/open\.aspx#i',
        '#/trk/open#i',
        '#/email/open(?:[/?]|$)#i',
        '#/emimp/#i',
    ];

    /**
     * @return array{html:string,count:int,hosts:string[]}
     */
    public static function clean(string $html): array
    {
        $count = 0;
        $hosts = [];
        $out = preg_replace_callback('/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', static function (array $m) use (&$count, &$hosts): string {
            $tag = $m[0];
            $attrs = self::attributes($tag);
            $src = html_entity_decode(trim($attrs['src'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!self::isRemote($src)) {
                return $tag; // cid:, data: etc. are kept
            }
            if (self::isTracker($src, $attrs)) {
                $count++;
                $host = strtolower((string)parse_url(str_starts_with($src, '//') ? 'https:' . $src : $src, PHP_URL_HOST));
                if ($host !== '' && !in_array($host, $hosts, true)) {
                    $hosts[] = $host;
                }
                return '';
            }
            return $tag;
        }, $html);
        return ['html' => $out ?? $html, 'count' => $count, 'hosts' => $hosts];
    }

    private static function isRemote(string $src): bool
    {
        return (bool)preg_match('#^(?:https?:)?//#i', $src);
    }

    /** @param array<string,string> $attrs */
    public static function isTracker(string $src, array $attrs): bool
    {
        $url = str_starts_with($src, '//') ? 'https:' . $src : $src;
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $path = (string)parse_url($url, PHP_URL_PATH);
        $query = (string)parse_url($url, PHP_URL_QUERY);
        foreach (self::HOSTS as $suffix => $pathRe) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                if ($pathRe === null || preg_match($pathRe, $path)) {
                    return true;
                }
            }
        }
        foreach (self::PATHS as $re) {
            if (preg_match($re, $path)) {
                return true;
            }
        }
        // tiny or hidden?
        $style = strtolower(preg_replace('/\s+/', '', $attrs['style'] ?? '') ?? '');
        $w = self::dimension($attrs['width'] ?? null, $style, 'width');
        $h = self::dimension($attrs['height'] ?? null, $style, 'height');
        if ($w !== null && $h !== null && $w <= 2 && $h <= 2) {
            return true;
        }
        if (($w !== null && $w === 0) || ($h !== null && $h === 0)) {
            return true;
        }
        if (preg_match('/display:none|visibility:hidden|opacity:0(?:[;.]0*)?(?:;|$)|max-height:0(?:px)?(?:;|$)|max-width:0(?:px)?(?:;|$)/', $style)) {
            return true;
        }
        // typical pixel file names without dimensions
        if ($w === null && $h === null && preg_match('#/(?:pixel|open|beacon|spacer)\.(?:gif|png)$#i', $path) && $query !== '') {
            return true;
        }
        return false;
    }

    private static function dimension(?string $attr, string $style, string $prop): ?int
    {
        if (preg_match('/(?:^|;)' . $prop . ':(\d+)(?:px)?(?:;|$|!)/', $style, $m)) {
            return (int)$m[1];
        }
        if ($attr !== null && preg_match('/^\s*(\d+)\s*(?:px)?\s*$/i', $attr, $m)) {
            return (int)$m[1];
        }
        return null;
    }

    /** @return array<string,string> */
    public static function attributes(string $tag): array
    {
        $out = [];
        if (preg_match_all('/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $tag, $ms, PREG_SET_ORDER)) {
            foreach ($ms as $m) {
                $name = strtolower($m[1]);
                if (!isset($out[$name])) {
                    $out[$name] = $m[2] !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? ''));
                }
            }
        }
        return $out;
    }
}
