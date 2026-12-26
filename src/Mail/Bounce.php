<?php
declare(strict_types=1);

namespace Catchalias\Mail;

/**
 * Builds a non-delivery report (DSN per RFC 3464) in Postfix style –
 * the way senders know it from "User unknown".
 */
final class Bounce
{
    public static function build(
        string $sender,
        string $recipient,
        MimePart $original,
        string $reportingDomain,
        string $status = '5.1.1',
        string $diagnostic = 'Recipient address rejected: User unknown'
    ): string {
        $boundary = 'dsn' . bin2hex(random_bytes(8));
        $date = date('r');
        $subject = $original->decodedHeader('Subject');
        $diag = '550 ' . $status . ' <' . $recipient . '>: ' . $diagnostic;

        $headers = [
            Header::fold('From', 'Mail Delivery System <MAILER-DAEMON@' . $reportingDomain . '>'),
            Header::fold('To', '<' . $sender . '>'),
            Header::fold('Subject', 'Undelivered Mail Returned to Sender'),
            'Date: ' . $date,
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $reportingDomain . '>',
            'Auto-Submitted: auto-replied',
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=delivery-status;' . "\r\n" . ' boundary="' . $boundary . '"',
        ];
        $orig = $original->header('Message-ID');
        if ($orig !== null) {
            $headers[] = Header::fold('In-Reply-To', $orig);
        }

        $human = "This is the mail system at host $reportingDomain.\r\n\r\n"
            . "I'm sorry to have to inform you that your message could not\r\n"
            . "be delivered to one or more recipients. It's attached below.\r\n\r\n"
            . "                   The mail system\r\n\r\n"
            . "<$recipient>: $diag\r\n";
        if ($subject !== '') {
            $human .= "\r\nOriginal subject: " . preg_replace('/[\r\n]+/', ' ', $subject) . "\r\n";
        }

        $status = "Reporting-MTA: dns; $reportingDomain\r\n"
            . "Arrival-Date: $date\r\n\r\n"
            . "Final-Recipient: rfc822; $recipient\r\n"
            . "Original-Recipient: rfc822;$recipient\r\n"
            . "Action: failed\r\n"
            . "Status: $status\r\n"
            . "Diagnostic-Code: smtp; $diag\r\n";

        return implode("\r\n", $headers) . "\r\n\r\n"
            . "This is a MIME-encapsulated message.\r\n\r\n"
            . "--$boundary\r\n"
            . "Content-Description: Notification\r\n"
            . "Content-Type: text/plain; charset=utf-8\r\n"
            . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode($human) . "\r\n\r\n"
            . "--$boundary\r\n"
            . "Content-Description: Delivery report\r\n"
            . "Content-Type: message/delivery-status\r\n\r\n"
            . $status . "\r\n"
            . "--$boundary\r\n"
            . "Content-Description: Undelivered Message Headers\r\n"
            . "Content-Type: text/rfc822-headers\r\n\r\n"
            . self::sevenBit($original->rawHeaders()) . "\r\n"
            . "--$boundary--\r\n";
    }

    private static function sevenBit(string $s): string
    {
        return preg_replace('/[^\x09\x0a\x0d\x20-\x7e]/', '?', $s) ?? $s;
    }
}
