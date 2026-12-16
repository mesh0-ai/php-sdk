<?php

declare(strict_types=1);

namespace Mesh0\Exception;

use Throwable;

/**
 * Thrown when the API returns a non-2xx response.
 *
 * The HTTP status code, parsed body (best-effort JSON), and a server-supplied
 * error id (when present) are all preserved so callers can log them or
 * surface them to support requests.
 */
class ApiException extends Mesh0Exception
{
    /** @param array<string, mixed>|null $body */
    public function __construct(
        string $message,
        public readonly int $statusCode,
        public readonly ?array $body = null,
        public readonly ?string $errorId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    /**
     * The specific error code: `reason` when present, else `error`.
     * Null when neither is a non-empty string.
     */
    public function errorCode(): ?string
    {
        return $this->bodyString('reason') ?? $this->bodyString('error');
    }

    /**
     * Human-readable prose: `detail` when present, else `message`.
     * Null when neither is a non-empty string.
     */
    public function detail(): ?string
    {
        return $this->bodyString('detail') ?? $this->bodyString('message');
    }

    private function bodyString(string $key): ?string
    {
        $value = $this->body[$key] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }
}
