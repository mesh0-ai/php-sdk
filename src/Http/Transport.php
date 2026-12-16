<?php

declare(strict_types=1);

namespace Mesh0\Http;

use Mesh0\Config;
use Mesh0\Exception\ApiException;
use Mesh0\Exception\AuthenticationException;
use Mesh0\Exception\BadRequestException;
use Mesh0\Exception\Mesh0Exception;
use Mesh0\Exception\NetworkException;
use Mesh0\Exception\NotFoundException;
use Mesh0\Exception\RateLimitException;
use Mesh0\Exception\ServerException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * PSR-18 HTTP transport with JSON encoding, auth, and retry-with-backoff.
 *
 * Retries are limited to idempotent failure modes — connect/transport errors,
 * `429`, and `5xx` — to keep the default behavior safe for both GET and POST
 * (mesh0's ingest path is idempotent on `event_id`, so duplicate-write risk
 * is bounded by the worker's dedup, not the client's retry policy).
 */
final class Transport
{
    private readonly ClientInterface $http;
    private readonly RequestFactoryInterface $requestFactory;
    private readonly StreamFactoryInterface $streamFactory;

    public function __construct(
        private readonly Config $config,
        ?ClientInterface $http = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ) {
        $this->http = $http ?? \Http\Discovery\Psr18ClientDiscovery::find();
        $this->requestFactory = $requestFactory ?? \Http\Discovery\Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory = $streamFactory ?? \Http\Discovery\Psr17FactoryDiscovery::findStreamFactory();
    }

    /**
     * Is the configured credential an open-mode instance token rather than
     * an API key? The server stores `Idempotency-Key` replays against an
     * API-key record, which an instance token does not have, so it refuses
     * the header (`400 idempotency_unsupported`) on that credential.
     */
    public function usesInstanceToken(): bool
    {
        return Config::isInstanceToken($this->config->apiKey);
    }

    /**
     * @param array<string, scalar|null> $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, $query, null);
    }

    /**
     * @param array<string, mixed>|null $body    Null sends no request body (no `Content-Type` either).
     * @param array<string, string>     $headers Extra per-request headers (e.g. `Idempotency-Key`).
     * @param bool                      $idempotent When false, retries are disabled — both transport
     *                                              errors and 5xx/429 fail through immediately. Use
     *                                              for create-endpoints that have no server-side
     *                                              dedup (no `Idempotency-Key` middleware).
     * @return array<string, mixed>
     */
    public function post(string $path, #[\SensitiveParameter] ?array $body, array $headers = [], bool $idempotent = true): array
    {
        return $this->request('POST', $path, [], $body, $headers, $idempotent);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public function patch(string $path, #[\SensitiveParameter] array $body, array $headers = [], bool $idempotent = true): array
    {
        return $this->request('PATCH', $path, [], $body, $headers, $idempotent);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public function put(string $path, #[\SensitiveParameter] array $body, array $headers = [], bool $idempotent = true): array
    {
        return $this->request('PUT', $path, [], $body, $headers, $idempotent);
    }

    /** @return array<string, mixed> */
    public function delete(string $path): array
    {
        return $this->request('DELETE', $path, [], null, []);
    }

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null  $body
     * @param array<string, string>      $headers
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $query, #[\SensitiveParameter] ?array $body, array $headers = [], bool $idempotent = true): array
    {
        $url = $this->buildUrl($path, $query);
        $request = $this->requestFactory->createRequest($method, $url)
            ->withHeader('Authorization', 'Bearer ' . $this->config->apiKey)
            ->withHeader('Accept', 'application/json')
            ->withHeader('User-Agent', $this->config->userAgent);

        foreach ($this->config->defaultHeaders as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $json = null;
        if ($body !== null) {
            // No JSON_THROW_ON_ERROR: a JsonException would carry the body,
            // secrets included, in its json_encode() trace frame, which
            // #[\SensitiveParameter] cannot redact. Fail from this frame instead.
            $json = json_encode($body, JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                throw new Mesh0Exception('Request body could not be encoded as JSON: ' . json_last_error_msg());
            }
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streamFactory->createStream($json));
        }

        // Per-call overrides (e.g. Idempotency-Key for /v1/alerts POSTs)
        // are applied last so they win over defaults.
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $attempt = 0;
        $maxAttempts = $idempotent ? $this->config->maxRetries + 1 : 1;
        while (true) {
            $attempt++;
            try {
                $response = $this->http->sendRequest($request);
            } catch (ClientExceptionInterface $e) {
                if ($attempt < $maxAttempts) {
                    $this->sleep($this->backoffMs($attempt));
                    continue;
                }
                // Built in this frame so the PSR-18 exception never sits in
                // the new exception's trace arguments.
                $class = self::clientExceptionClass($e);
                throw new NetworkException(
                    sprintf('HTTP request failed (%s): %s', $class, $this->redact($e->getMessage(), $json)),
                    $class,
                );
            }

            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return $this->decode($response);
            }

            // Retry on transient failures only; never retry 4xx other than 429.
            if (($status >= 500 || $status === 429) && $attempt < $maxAttempts) {
                $delayMs = $this->retryAfterMs($response) ?? $this->backoffMs($attempt);
                $this->sleep($delayMs);
                continue;
            }

            throw $this->errorFor($response);
        }
    }

    /**
     * PSR-18 failures are wrapped without keeping the original exception:
     * request/network exceptions hold the request (bearer header and body),
     * so chaining it as `previous` would hand both to any error reporter
     * that walks the chain or calls `getRequest()`. This applies to every
     * request, since the bearer token is always present. Only the class name
     * and a redacted message survive.
     */
    private static function clientExceptionClass(#[\SensitiveParameter] ClientExceptionInterface $e): string
    {
        $class = $e::class;
        // Anonymous class names carry a NUL byte followed by the file path.
        $nul = strpos($class, "\0");
        return $nul === false ? $class : substr($class, 0, $nul);
    }

    /**
     * Best-effort scrub of a transport message: the bearer token, the wire
     * body and every string value in it (including values of JSON strings
     * nested in it, raw and JSON-escaped) are replaced with `[redacted]`.
     */
    private function redact(#[\SensitiveParameter] string $message, #[\SensitiveParameter] ?string $json): string
    {
        $needles = [$this->config->apiKey];
        if ($json !== null) {
            $needles[] = $json;
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $this->collectSecrets($decoded, $needles);
            }
        }
        $needles = array_values(array_unique(array_filter(
            $needles,
            static fn (string $n): bool => strlen($n) >= 4,
        )));
        usort($needles, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $message = str_replace($needles, '[redacted]', $message);
        return (string) preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $message);
    }

    /**
     * @param array<mixed> $value
     * @param list<string> $out
     */
    private function collectSecrets(#[\SensitiveParameter] array $value, array &$out): void
    {
        foreach ($value as $leaf) {
            if (is_array($leaf)) {
                $this->collectSecrets($leaf, $out);
                continue;
            }
            if (!is_string($leaf)) {
                continue;
            }
            $out[] = $leaf;
            $escaped = $leaf;
            for ($i = 0; $i < 2; $i++) {
                $encoded = json_encode($escaped, JSON_UNESCAPED_SLASHES);
                if ($encoded === false) {
                    break;
                }
                $escaped = substr($encoded, 1, -1);
                $out[] = $escaped;
            }
            $nested = json_decode($leaf, true);
            if (is_array($nested)) {
                $this->collectSecrets($nested, $out);
            }
        }
    }

    /** @param array<string, scalar|null> $query */
    private function buildUrl(string $path, array $query): string
    {
        $base = rtrim($this->config->baseUrl, '/');
        $path = '/' . ltrim($path, '/');
        $url = $base . $path;
        if ($query !== []) {
            $filtered = array_filter(
                $query,
                static fn (mixed $v): bool => $v !== null && $v !== '',
            );
            if ($filtered !== []) {
                $url .= '?' . http_build_query($filtered);
            }
        }
        return $url;
    }

    /** @return array<string, mixed> */
    private function decode(ResponseInterface $response): array
    {
        $body = (string) $response->getBody();
        if ($body === '') {
            return [];
        }
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ApiException(
                'Failed to decode JSON response: ' . $e->getMessage(),
                $response->getStatusCode(),
                null,
                null,
                $e,
            );
        }
        if (!is_array($decoded)) {
            throw new ApiException(
                'Unexpected non-object JSON response',
                $response->getStatusCode(),
            );
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function errorFor(ResponseInterface $response): ApiException
    {
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        /** @var array<string, mixed>|null $parsed */
        $parsed = null;
        if ($body !== '') {
            try {
                /** @var mixed $maybe */
                $maybe = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($maybe)) {
                    /** @var array<string, mixed> $maybe */
                    $parsed = $maybe;
                }
            } catch (\JsonException) {
                // leave $parsed null — non-JSON error body is fine
            }
        }

        $errorId = is_string($parsed['errorId'] ?? null) ? $parsed['errorId'] : null;
        $reason = is_string($parsed['reason'] ?? null) ? $parsed['reason'] : null;
        $error = is_string($parsed['error'] ?? null) ? $parsed['error'] : null;
        $message = sprintf(
            'mesh0 API error (status=%d%s%s)',
            $status,
            $error !== null ? ", error=$error" : '',
            $reason !== null ? ", reason=$reason" : '',
        );

        return match (true) {
            $status === 401, $status === 403 => new AuthenticationException($message, $status, $parsed, $errorId),
            $status === 404 => new NotFoundException($message, $status, $parsed, $errorId),
            $status === 429 => new RateLimitException($message, $status, $parsed, $errorId, $this->retryAfterSeconds($response)),
            $status >= 400 && $status < 500 => new BadRequestException($message, $status, $parsed, $errorId),
            $status >= 500 => new ServerException($message, $status, $parsed, $errorId),
            default => new ApiException($message, $status, $parsed, $errorId),
        };
    }

    private function retryAfterSeconds(ResponseInterface $response): ?int
    {
        $h = $response->getHeaderLine('Retry-After');
        if ($h === '') {
            return null;
        }
        if (ctype_digit($h)) {
            return (int) $h;
        }
        $ts = strtotime($h);
        if ($ts === false) {
            return null;
        }
        return max(0, $ts - time());
    }

    private function retryAfterMs(ResponseInterface $response): ?int
    {
        $s = $this->retryAfterSeconds($response);
        return $s === null ? null : $s * 1000;
    }

    /** Exponential backoff with jitter, capped at 5s. */
    private function backoffMs(int $attempt): int
    {
        $base = min(5000, 200 * (2 ** ($attempt - 1)));
        return $base + random_int(0, (int) ($base / 2));
    }

    private function sleep(int $ms): void
    {
        usleep($ms * 1000);
    }
}
