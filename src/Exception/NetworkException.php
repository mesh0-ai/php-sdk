<?php

declare(strict_types=1);

namespace Mesh0\Exception;

/**
 * Thrown when the HTTP request never reaches the server (DNS, TLS, timeout, …).
 *
 * The underlying PSR-18 exception is deliberately NOT kept as `getPrevious()`:
 * PSR-18 request/network exceptions carry the request, and with it the
 * `Authorization: Bearer` header and the body (which can hold secrets such
 * as a service-account key). Instead the SDK keeps the client exception's
 * class name in {@see $clientExceptionClass} and its message, with the
 * bearer token and request-body values redacted, in this exception's message.
 */
final class NetworkException extends Mesh0Exception
{
    /**
     * @param string|null $clientExceptionClass Class name of the PSR-18 exception
     *                                          that caused this failure.
     */
    public function __construct(
        string $message = '',
        public readonly ?string $clientExceptionClass = null,
    ) {
        parent::__construct($message);
    }
}
