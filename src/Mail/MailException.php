<?php
declare(strict_types=1);

namespace Catchalias\Mail;

/** IMAP/SMTP error. $temporary = retry later. */
class MailException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $temporary = true, int $code = 0)
    {
        parent::__construct($message, $code);
    }
}
