<?php

declare(strict_types=1);

namespace Mesh0\Tests\Unit;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Mesh0\Config;
use Mesh0\Exception\ApiException;
use Mesh0\Exception\AuthenticationException;
use Mesh0\Exception\BadRequestException;
use Mesh0\Exception\Mesh0Exception;
use Mesh0\Exception\NetworkException;
use Mesh0\Exception\NotFoundException;
use Mesh0\Http\Transport;
use Mesh0\Resource\Export;
use Mesh0\Tests\Support\MockHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\NetworkExceptionInterface as PsrNetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;

final class ExportResourceTest extends TestCase
{
    private const SENTINEL = '-----SENTINEL-----';

    private MockHttpClient $mock;
    private Export $export;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock = new MockHttpClient();
        $this->export = $this->build(0);
    }

    private function build(int $maxRetries): Export
    {
        $factory = new HttpFactory();
        return new Export(new Transport(
            new Config(apiKey: self::token(), maxRetries: $maxRetries),
            $this->mock,
            $factory,
            $factory,
        ));
    }

    /** Org-scoped tokens are JWTs; Config must accept one as-is. */
    private static function token(): string
    {
        return rtrim(strtr(base64_encode('{"alg":"EdDSA"}'), '+/', '-_'), '=') . '.e30.c2ln';
    }

    /** @return array<string, mixed> */
    private function sentinelConfig(): array
    {
        return [
            'destination' => ['type' => 'gcs', 'bucket' => 'b', 'prefix' => 'p'],
            'credentials' => ['service_account_json' => json_encode([
                'type' => 'service_account',
                'client_email' => 'x@y.iam.gserviceaccount.com',
                'private_key' => self::SENTINEL,
            ], JSON_THROW_ON_ERROR)],
        ];
    }

    public function testGetProject(): void
    {
        $this->mock->queueJson(200, ['mode' => 'inherit', 'effective_enabled' => false]);

        $resp = $this->export->getProject();

        $req = $this->mock->lastRequest();
        $this->assertSame('GET', $req->getMethod());
        $this->assertSame('/v1/export', $req->getUri()->getPath());
        $this->assertSame('inherit', $resp['mode']);
    }

    public function testUpdateProjectPutsBody(): void
    {
        $this->mock->queueJson(200, ['mode' => 'enabled']);

        $resp = $this->export->updateProject(['mode' => 'enabled', 'prefix_override' => '']);

        $req = $this->mock->lastRequest();
        $this->assertSame('PUT', $req->getMethod());
        $this->assertSame('/v1/export', $req->getUri()->getPath());
        $this->assertSame(['mode' => 'enabled', 'prefix_override' => ''], $this->mock->lastJsonBody());
        $this->assertSame('enabled', $resp['mode']);
    }

    public function testGetOrgReturnsBody(): void
    {
        $this->mock->queueJson(200, ['default_enabled' => true]);

        $resp = $this->export->getOrg();

        $req = $this->mock->lastRequest();
        $this->assertSame('GET', $req->getMethod());
        $this->assertSame('/v1/org/export', $req->getUri()->getPath());
        $this->assertSame(['default_enabled' => true], $resp);
    }

    /** @return array<string, array{string}> */
    public static function codeFields(): array
    {
        return ['reason' => ['reason'], 'error' => ['error']];
    }

    #[DataProvider('codeFields')]
    public function testGetOrgReturnsNullWhenNotConfigured(string $field): void
    {
        $this->mock->queueJson(404, [$field => 'export_not_configured']);
        $this->assertNull($this->export->getOrg());
    }

    #[DataProvider('codeFields')]
    public function testGetOrgRethrowsOrgNotProvisioned(string $field): void
    {
        $this->mock->queueJson(404, [$field => 'org_not_provisioned']);
        $this->expectException(NotFoundException::class);
        $this->export->getOrg();
    }

    public function testGetOrgRethrowsUncodedNotFound(): void
    {
        $this->mock->queueJson(404, ['error' => 'not_found']);
        $this->expectException(NotFoundException::class);
        $this->export->getOrg();
    }

    public function testPutOrgSendsBody(): void
    {
        $this->mock->queueJson(200, ['default_enabled' => true]);
        $config = $this->sentinelConfig();

        $resp = $this->export->putOrg($config);

        $req = $this->mock->lastRequest();
        $this->assertSame('PUT', $req->getMethod());
        $this->assertSame('/v1/org/export', $req->getUri()->getPath());
        $this->assertSame($config, $this->mock->lastJsonBody());
        // The key really is sent, so the hygiene tests below prove something.
        $this->assertStringContainsString(self::SENTINEL, (string) $req->getBody());
        $this->assertSame(['default_enabled' => true], $resp);
    }

    public function testDeleteOrgAcceptsEmpty204(): void
    {
        $this->mock->queueRaw(new Response(204));

        $this->export->deleteOrg();

        $req = $this->mock->lastRequest();
        $this->assertSame('DELETE', $req->getMethod());
        $this->assertSame('/v1/org/export', $req->getUri()->getPath());
    }

    public function testTestOrgWithoutArgumentSendsNoBody(): void
    {
        $this->mock->queueJson(200, ['ok' => true]);

        $resp = $this->export->testOrg();

        $req = $this->mock->lastRequest();
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('/v1/org/export/test', $req->getUri()->getPath());
        $this->assertSame('', (string) $req->getBody());
        $this->assertFalse($req->hasHeader('Content-Type'));
        $this->assertSame(['ok' => true], $resp);
    }

    public function testTestOrgWithConfigSendsBody(): void
    {
        $this->mock->queueJson(200, ['ok' => true]);
        $config = ['destination' => ['type' => 'gcs', 'bucket' => 'b']];

        $this->export->testOrg($config);

        $this->assertSame($config, $this->mock->lastJsonBody());
        $this->assertSame('application/json', $this->mock->lastRequest()->getHeaderLine('Content-Type'));
    }

    public function testTestOrgReturnsFailedProbeWithoutThrowing(): void
    {
        $body = ['ok' => false, 'reason' => 'bucket_access_denied', 'detail' => 'denied'];
        $this->mock->queueJson(200, $body);

        $this->assertSame($body, $this->export->testOrg());
    }

    public function testTestOrgMalformedBodyThrows(): void
    {
        $this->mock->queueJson(400, ['error' => 'bad_request', 'reason' => 'invalid_bucket']);
        $this->expectException(BadRequestException::class);
        $this->export->testOrg(['destination' => ['bucket' => '!']]);
    }

    public function testListOrgProjectsNoArgumentsSendsNoQuery(): void
    {
        $this->mock->queueJson(200, ['projects' => [], 'next_cursor' => null]);

        $this->export->listOrgProjects();

        $uri = $this->mock->lastRequest()->getUri();
        $this->assertSame('/v1/org/export/projects', $uri->getPath());
        $this->assertSame('', $uri->getQuery());
    }

    public function testListOrgProjectsPassesCursorAndLimitAndReturnsEnvelope(): void
    {
        $envelope = ['projects' => [['project_id' => 'p1', 'workspace' => 'workspace-1']], 'next_cursor' => 'c2'];
        $this->mock->queueJson(200, $envelope);

        $resp = $this->export->listOrgProjects('c1', 50);

        $this->assertSame('cursor=c1&limit=50', $this->mock->lastRequest()->getUri()->getQuery());
        $this->assertSame($envelope, $resp);
    }

    /** @return array<string, array{int, string, class-string<ApiException>}> */
    public static function errorCodes(): array
    {
        return [
            'export_not_configured' => [404, 'export_not_configured', NotFoundException::class],
            'org_not_provisioned' => [404, 'org_not_provisioned', NotFoundException::class],
            'credentials_required' => [400, 'credentials_required', BadRequestException::class],
            'invalid_credentials' => [400, 'invalid_credentials', BadRequestException::class],
            'invalid_bucket' => [400, 'invalid_bucket', BadRequestException::class],
            'invalid_prefix' => [400, 'invalid_prefix', BadRequestException::class],
            'invalid_filter' => [400, 'invalid_filter', BadRequestException::class],
            'invalid_mode' => [400, 'invalid_mode', BadRequestException::class],
            'invalid_start_from' => [400, 'invalid_start_from', BadRequestException::class],
            'bucket_access_denied' => [422, 'bucket_access_denied', BadRequestException::class],
            'org_scope_required' => [403, 'org_scope_required', AuthenticationException::class],
            'workspace_required' => [403, 'workspace_required', AuthenticationException::class],
        ];
    }

    /** @param class-string<ApiException> $class */
    #[DataProvider('errorCodes')]
    public function testErrorCodeMapsToExceptionAndAccessor(int $status, string $code, string $class): void
    {
        $this->mock->queueJson($status, ['error' => 'x', 'reason' => $code, 'detail' => 'prose']);

        try {
            $this->export->getProject();
            $this->fail('expected exception');
        } catch (ApiException $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertSame($code, $e->errorCode());
            $this->assertSame('prose', $e->detail());
        }
    }

    public function testApiExceptionAccessorFallbacks(): void
    {
        $e = new ApiException('m', 400, ['error' => 'bad_request', 'reason' => 'invalid_bucket', 'detail' => 'd', 'message' => 'm']);
        $this->assertSame('invalid_bucket', $e->errorCode());
        $this->assertSame('d', $e->detail());

        $e = new ApiException('m', 400, ['error' => 'invalid_bucket', 'message' => 'gcs said no']);
        $this->assertSame('invalid_bucket', $e->errorCode());
        $this->assertSame('gcs said no', $e->detail());

        $e = new ApiException('m', 400, ['reason' => '', 'error' => 'invalid_prefix', 'detail' => '', 'message' => 'fallback']);
        $this->assertSame('invalid_prefix', $e->errorCode());
        $this->assertSame('fallback', $e->detail());

        foreach ([null, [], ['reason' => 5, 'detail' => ['x']]] as $body) {
            $e = new ApiException('m', 500, $body);
            $this->assertNull($e->errorCode());
            $this->assertNull($e->detail());
        }
    }

    /** @return array<string, array{string}> */
    public static function retriedCalls(): array
    {
        return [
            'updateProject' => ['updateProject'],
            'putOrg' => ['putOrg'],
            'deleteOrg' => ['deleteOrg'],
            'testOrg' => ['testOrg'],
        ];
    }

    #[DataProvider('retriedCalls')]
    public function testCallsRetryOn503(string $method): void
    {
        $export = $this->build(2);
        $this->mock->queueJson(503, ['error' => 'unavailable']);
        $this->mock->queueJson(200, ['ok' => true]);

        match ($method) {
            'updateProject' => $export->updateProject(['mode' => 'enabled']),
            'putOrg' => $export->putOrg($this->sentinelConfig()),
            'deleteOrg' => $export->deleteOrg(),
            default => $export->testOrg(),
        };

        $this->assertCount(2, $this->mock->requests);
    }

    public function testApiErrorNeverExposesKey(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $this->mock->queueJson(422, ['error' => 'unprocessable', 'reason' => 'bucket_access_denied', 'detail' => 'denied']);
            try {
                $this->export->putOrg($this->sentinelConfig());
                $this->fail('expected exception');
            } catch (ApiException $e) {
                $this->assertStringNotContainsString(self::SENTINEL, $e->getMessage());
                $this->assertStringNotContainsString(self::SENTINEL, $e->getTraceAsString());
                // getTraceAsString() prints arrays as "Array"; error reporters read the raw frames.
                $this->assertStringNotContainsString(self::SENTINEL, print_r($e->getTrace(), true));
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }
    }

    public function testUnencodableBodyNeverExposesKey(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $config = $this->sentinelConfig();
            $config['destination'] = ['type' => 'gcs', 'bucket' => 'b', 'prefix' => "bad\xB1utf8"];
            try {
                $this->export->putOrg($config);
                $this->fail('expected exception');
            } catch (\Throwable $e) {
                $this->assertInstanceOf(Mesh0Exception::class, $e);
                $this->assertCount(0, $this->mock->requests);
                for ($x = $e; $x !== null; $x = $x->getPrevious()) {
                    $this->assertStringNotContainsString(self::SENTINEL, $x->getMessage());
                    $this->assertStringNotContainsString(self::SENTINEL, print_r($x->getTrace(), true));
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }
    }

    public function testTestOrgWithEmptyArraySendsNoBody(): void
    {
        $this->mock->queueJson(200, ['ok' => true]);

        $this->export->testOrg([]);

        $this->assertSame('', (string) $this->mock->lastRequest()->getBody());
    }

    public function testNetworkErrorNeverExposesKey(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $this->mock->queueException(new class ('connection refused') extends \RuntimeException implements ClientExceptionInterface {});
            try {
                $this->export->testOrg($this->sentinelConfig());
                $this->fail('expected exception');
            } catch (NetworkException $e) {
                $this->assertStringNotContainsString(self::SENTINEL, $e->getMessage());
                $this->assertStringNotContainsString(self::SENTINEL, $e->getTraceAsString());
                // getTraceAsString() prints arrays as "Array"; error reporters read the raw frames.
                $this->assertStringNotContainsString(self::SENTINEL, print_r($e->getTrace(), true));
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }
    }

    public function testRequestBearingNetworkErrorNeverExposesKeyOrToken(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $export = $this->build(2);
            // A hostile-but-legal client: the request rides on the exception
            // and the message echoes the auth header and the wire body.
            $throw = static fn (RequestInterface $request): \Throwable => new class ($request) extends \RuntimeException implements PsrNetworkExceptionInterface {
                public function __construct(private readonly RequestInterface $request)
                {
                    parent::__construct(sprintf(
                        'Could not resolve host: api.mesh0.ai (Authorization: %s) body=%s',
                        $request->getHeaderLine('Authorization'),
                        (string) $request->getBody(),
                    ));
                }

                public function getRequest(): RequestInterface
                {
                    return $this->request;
                }
            };
            $this->mock->queueExceptionFor($throw);
            $this->mock->queueExceptionFor($throw);
            $this->mock->queueExceptionFor($throw);

            try {
                $export->putOrg($this->sentinelConfig());
                $this->fail('expected exception');
            } catch (\Throwable $e) {
                $this->assertInstanceOf(NetworkException::class, $e);
                // maxRetries=2: three attempts, as before.
                $this->assertCount(3, $this->mock->requests);
                $this->assertStringContainsString('Could not resolve host', $e->getMessage());
                // The client exception's class survives as a diagnostic.
                $this->assertSame('RuntimeException@anonymous', $e->clientExceptionClass);
                $this->assertStringContainsString('RuntimeException@anonymous', $e->getMessage());

                $secrets = [self::SENTINEL, self::token()];
                for ($x = $e; $x !== null; $x = $x->getPrevious()) {
                    $this->assertNotInstanceOf(PsrNetworkExceptionInterface::class, $x);
                    $this->assertNotInstanceOf(RequestExceptionInterface::class, $x);
                    // PHPUnit's runner frames take this TestCase as an argument,
                    // and its mock records every request; skip those frames.
                    $frames = array_filter(
                        $x->getTrace(),
                        static fn (array $f): bool => !str_starts_with($f['class'] ?? '', 'PHPUnit\\'),
                    );
                    foreach ($secrets as $secret) {
                        $this->assertStringNotContainsString($secret, $x->getMessage());
                        $this->assertStringNotContainsString($secret, $x->getTraceAsString());
                        $this->assertStringNotContainsString($secret, print_r($frames, true));
                    }
                    if (method_exists($x, 'getRequest')) {
                        $this->fail('a reachable exception exposes getRequest()');
                    }
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
        }
    }
}
