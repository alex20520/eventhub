<?php

declare(strict_types=1);

namespace App\Error;

use Symfony\Component\HttpFoundation\JsonResponse;

final readonly class ErrorResponse
{
    /** @param array<string, mixed>|object $details */
    public function __construct(
        public string $code,
        public string $message,
        public array|object $details = [],
        public string $requestId = '',
    ) {
    }

    /** @param array<string, mixed>|object $details */
    public static function json(string $code, string $message, array|object $details = [], int $status = 409, ?string $requestId = null): JsonResponse
    {
        $body = new self($code, $message, $details, $requestId ?? self::requestId());

        return new JsonResponse([
            'error' => [
                'code' => $body->code,
                'message' => $body->message,
                'details' => self::asObject($body->details),
                'requestId' => $body->requestId,
            ],
        ], $status);
    }

    public static function requestId(): string
    {
        return 'EH-REQ-'.bin2hex(random_bytes(12));
    }

    /** The API requires empty details to serialize as {}, not []. */
    private static function asObject(array|object $details): object
    {
        return (object) $details;
    }
}
