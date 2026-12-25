<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Statio\Domain\IpMasker;
use Statio\Services\ExternalLeadInboxService;
use Statio\Services\NotificationRouter;
use Statio\Storage\LeadRepository;
use Statio\Storage\RateLimitRepository;
use Statio\Storage\SiteRepository;
use Statio\Support\Config;
use Statio\Support\Logger;
use Statio\Support\Mailer;

/**
 * Integration tests for ExternalLeadInboxService::handle() — exercises the
 * HTTP-layer rejection contract end-to-end (auth header shape, body size,
 * payload JSON shape) with REAL repositories instantiated against a stub
 * PDO. These cases short-circuit before any DB query, so the stub PDO is
 * never asked to prepare or execute anything.
 *
 * DB-backed cases (bearer-not-found 401, cross-site 403, full happy-path
 * insert) need a real Postgres and are not tested here.
 */
#[CoversClass(ExternalLeadInboxService::class)]
final class ExternalLeadInboxServiceTest extends TestCase
{
    private function service(): ExternalLeadInboxService
    {
        $pdo            = $this->createStub(PDO::class);
        $logger         = new Logger('php://memory');
        $config         = new Config([]);
        $mailer         = new Mailer($config, $logger);
        $leads          = new LeadRepository($pdo);
        $testKey        = str_repeat('a', 64);
        $sites          = new SiteRepository($pdo, new \Statio\Domain\SecretBox($testKey), $testKey);
        $rateLimits     = new RateLimitRepository($pdo);
        $notifications  = new NotificationRouter($leads, $logger, $mailer, $config, $pdo);

        return new ExternalLeadInboxService(
            db:            $pdo,
            sites:         $sites,
            leads:         $leads,
            rateLimits:    $rateLimits,
            notifications: $notifications,
            ipMasker:      new IpMasker(),
            logger:        $logger,
        );
    }

    private const VALID_BEARER = 'Bearer aaaaaaaaaaaaaaaa1234567890ABCDEF';

    #[Test]
    public function rejects_missing_authorization_header(): void
    {
        $r = $this->service()->handle('{}', '', '1.2.3.4', 'UA', null);
        self::assertSame(401, $r['status']);
    }

    #[Test]
    public function rejects_basic_auth_instead_of_bearer(): void
    {
        $r = $this->service()->handle('{}', 'Basic dXNlcjpwYXNz', '1.2.3.4', 'UA', null);
        self::assertSame(401, $r['status']);
    }

    #[Test]
    public function rejects_bearer_token_too_short(): void
    {
        // Regex requires {16,512}; 15 chars must be rejected.
        $r = $this->service()->handle('{}', 'Bearer abc1234567890ab', '1.2.3.4', 'UA', null);
        self::assertSame(401, $r['status']);
    }

    #[Test]
    public function rejects_bearer_with_disallowed_characters(): void
    {
        // Regex requires [A-Za-z0-9_\-]; '$' and '.' are rejected.
        $r = $this->service()->handle('{}', 'Bearer abc$$$abc.def.ghijkl', '1.2.3.4', 'UA', null);
        self::assertSame(401, $r['status']);
    }

    #[Test]
    public function rejects_oversize_request_body(): void
    {
        $big = str_repeat('a', ExternalLeadInboxService::MAX_BODY_BYTES + 1);
        $r   = $this->service()->handle($big, self::VALID_BEARER, null, null, null);
        self::assertSame(413, $r['status']);
    }

    #[Test]
    public function rejects_malformed_json_body(): void
    {
        $r = $this->service()->handle('{not valid json', self::VALID_BEARER, null, null, null);
        self::assertSame(400, $r['status']);
        self::assertSame('bad json', $r['body']['error'] ?? null);
    }

    #[Test]
    public function rejects_non_object_json_payload(): void
    {
        $r = $this->service()->handle('"just a string"', self::VALID_BEARER, null, null, null);
        self::assertSame(400, $r['status']);
        self::assertSame('payload must be object', $r['body']['error'] ?? null);
    }

}
