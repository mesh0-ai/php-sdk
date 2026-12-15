<?php

declare(strict_types=1);

namespace Mesh0\Exception;

/**
 * Thrown on 401 / 403 — the API key is missing, malformed, or revoked, or the
 * token's scope is wrong for the route (`workspace_required`, `org_scope_required`).
 */
final class AuthenticationException extends ApiException
{
}
