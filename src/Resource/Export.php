<?php

declare(strict_types=1);

namespace Mesh0\Resource;

use Mesh0\Exception\NotFoundException;
use Mesh0\Http\Transport;

/**
 * `/v1/export` and `/v1/org/export*` — GCS data export.
 *
 * Two token scopes, so one `Client` is one token. The project methods
 * ({@see getProject()}, {@see updateProject()}) need a workspace-scoped
 * token. The org methods (`*Org*`) need an org-scoped token, so build a
 * separate `Client` with it. Calling a method with the wrong scope throws
 * `AuthenticationException` (`workspace_required` / `org_scope_required`).
 *
 * Wire shapes are snake_case. Responses and inputs are opaque assoc
 * arrays so new server fields land without an SDK release; the SDK does
 * no client-side validation (the server owns the `invalid_*` codes).
 * Read a failure's code with `ApiException::errorCode()`.
 *
 * The service-account key travels as
 * `$config['credentials']['service_account_json']` (a JSON string). It is
 * write-only: the server never returns it. The SDK never decodes, logs or
 * stores it, and marks it `#[\SensitiveParameter]` so it stays out of
 * stack traces. Do not serialize `getPrevious()` of a `NetworkException`
 * raised by an org call: the underlying PSR-18 exception can hold the
 * request, including the key.
 *
 * PUT, DELETE and the probe are idempotent, so all calls keep the default
 * retries.
 */
final class Export
{
    public function __construct(private readonly Transport $http)
    {
    }

    /**
     * This project's export settings and status. Returns 200 even when no
     * org config exists (`org_configured: false`).
     *
     * @return array<string, mixed>
     */
    public function getProject(): array
    {
        return $this->http->get('/v1/export');
    }

    /**
     * Update this project's export settings. Omitted fields are unchanged;
     * an empty string clears `prefix_override` or `filter`. Accepted keys:
     * `mode`, `prefix_override`, `filter`, `start_from`.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed> The project body.
     */
    public function updateProject(array $input): array
    {
        return $this->http->put('/v1/export', $input);
    }

    /**
     * The org-level export config, or null when none is configured
     * (`404 export_not_configured`). Other 404s, such as
     * `org_not_provisioned`, still throw.
     *
     * @return array<string, mixed>|null
     */
    public function getOrg(): ?array
    {
        try {
            return $this->http->get('/v1/org/export');
        } catch (NotFoundException $e) {
            if ($e->errorCode() === 'export_not_configured') {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Create or replace the org export config. `credentials` is required on
     * create and may be omitted on update to keep the stored key. The server
     * probes the bucket first and refuses to save on failure
     * (`422 bucket_access_denied`).
     *
     * @param array<string, mixed> $config `destination`, `credentials`, `default_enabled`.
     * @return array<string, mixed> The org body (same shape as {@see getOrg()}).
     */
    public function putOrg(#[\SensitiveParameter] array $config): array
    {
        return $this->http->put('/v1/org/export', $config);
    }

    /** Delete the org config and stored key. Every project stops exporting. */
    public function deleteOrg(): void
    {
        $this->http->delete('/v1/org/export');
    }

    /**
     * Probe a destination by writing and deleting a marker object. With no
     * argument it tests the stored config. With a PUT-shaped `$config` it
     * tests that instead, using the stored key when `credentials` is omitted.
     *
     * A failed probe is a normal return, `['ok' => false, 'reason' => …,
     * 'detail' => …]`. A malformed `$config` throws `BadRequestException`.
     *
     * @param array<string, mixed>|null $config
     * @return array<string, mixed>
     */
    public function testOrg(#[\SensitiveParameter] ?array $config = null): array
    {
        // An empty array would encode as a JSON list, which the server
        // refuses; it means the same as no body: test the stored config.
        return $this->http->post('/v1/org/export/test', $config === [] ? null : $config);
    }

    /**
     * Per-project export status for the org. Returns the whole envelope,
     * `{projects: list, next_cursor: ?string}`. The server caps `limit`
     * at 500.
     *
     * @return array<string, mixed>
     */
    public function listOrgProjects(?string $cursor = null, ?int $limit = null): array
    {
        return $this->http->get('/v1/org/export/projects', ['cursor' => $cursor, 'limit' => $limit]);
    }
}
