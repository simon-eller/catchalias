<?php
declare(strict_types=1);

namespace Catchalias\Web;

/** An API error that is sent to the client as JSON (or plain text, like addy.io does in a few places). */
final class ApiException extends \RuntimeException
{
    /** @param array<string,mixed>|string $body */
    public function __construct(public readonly int $status, public readonly array|string $body)
    {
        parent::__construct(is_string($body) ? $body : (string)($body['message'] ?? ''), $status);
    }

    public static function message(int $status, string $message): self
    {
        return new self($status, ['message' => $message]);
    }

    /** Laravel-style validation error, as the addy.io apps expect it. */
    public static function validation(string $field, string $message): self
    {
        return new self(422, ['message' => $message, 'errors' => [$field => [$message]]]);
    }
}
