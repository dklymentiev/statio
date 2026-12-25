<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Statio\Domain\IpMasker;
use Statio\Domain\SecretBox;
use Statio\Services\CheckoutService;
use Statio\Storage\AuditRepository;
use Statio\Storage\Database;
use Statio\Storage\IngestCounters;
use Statio\Storage\RateLimitRepository;
use Statio\Storage\SiteRepository;
use Statio\Support\Config;
use Statio\Support\Logger;

/**
 * Whose order it is: the server half of the cross-domain sales chain. The browser half is
 * tests/e2e/sales-chain.spec.js. Needs a migrated throwaway Postgres and STATIO_TEST_DB=1. Rows
 * are committed and deleted after each test.
 */
#[CoversClass(CheckoutService::class)]
final class CheckoutVisitorLinkTest extends TestCase
{
    private const VISITOR = '11111111-2222-4333-8444-555555555555';

    private PDO $db;
    private CheckoutService $service;

    protected function setUp(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') {
            self::markTestSkipped('STATIO_TEST_DB is not set');
        }
        $this->db = Database::connect(Config::fromEnv(null));
        $this->db->exec("DELETE FROM statio.sites WHERE id = 'cv-site'");
        $this->db->exec("DELETE FROM statio.users WHERE email = 'cv@example.com'");
        $key = str_repeat('a', 64);
        $owner = (int) $this->one("INSERT INTO statio.users (email) VALUES ('cv@example.com') RETURNING id");
        $sites = new SiteRepository($this->db, new SecretBox($key), $key);
        $sites->create('cv-site', 'cv-guid', 'cv.example', null, $owner);
        $this->one("INSERT INTO statio.visitors (site_id, visitor_token) VALUES ('cv-site', '" . self::VISITOR . "') RETURNING id");
        $this->service = new CheckoutService(
            db: $this->db, sites: $sites, rateLimits: new RateLimitRepository($this->db),
            counters: new IngestCounters($this->db), audit: new AuditRepository($this->db),
            ipMasker: new IpMasker(), logger: new Logger('php://memory'), rateBlock: 120, privacyTruncateIp: true,
        );
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) return;
        $this->db->exec("DELETE FROM statio.sites WHERE id = 'cv-site'");
        $this->db->exec("DELETE FROM statio.users WHERE email = 'cv@example.com'");
    }

    private function one(string $sql): mixed
    {
        return $this->db->query($sql)->fetchColumn();
    }

    private function order(string $id, ?string $visitor): int
    {
        return $this->service->handle(json_encode([
            'site_guid' => 'cv-guid', 'event_type' => 'purchase', 'order_id' => $id,
            'value' => 42.98, 'currency' => 'USD', 'items' => 1, 'visitor_token' => $visitor,
        ], JSON_THROW_ON_ERROR), '203.0.113.7', 'Mozilla/5.0 (Macintosh) Safari/605')['status'];
    }

    /** @return list<string> visitor of each stored purchase */
    private function buyers(): array
    {
        return $this->db->query("SELECT v.visitor_token FROM statio.events e JOIN statio.sessions s ON s.id = e.session_id
            JOIN statio.visitors v ON v.id = s.visitor_id WHERE e.site_id = 'cv-site' AND e.event_type = 'purchase' ORDER BY e.id")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testKnownVisitorOwnsTheOrderEvenWhenItIsSentTwice(): void
    {
        self::assertLessThan(300, $this->order('A-1', self::VISITOR));
        self::assertLessThan(300, $this->order('A-1', self::VISITOR));
        self::assertSame([self::VISITOR], $this->buyers());
        self::assertSame(1, (int) $this->one("SELECT count(*) FROM statio.visitors WHERE site_id = 'cv-site'"));
    }

    public function testOrderOfAnUnknownOrMissingVisitorIsKeptUnderItsOwn(): void
    {
        self::assertLessThan(300, $this->order('B-1', '99999999-2222-4333-8444-555555555555'));
        self::assertLessThan(300, $this->order('B-2', null));
        self::assertCount(2, $this->buyers());
        foreach ($this->buyers() as $token) self::assertStringStartsWith('ck-', $token);
    }

    /** What a wrong storefront snippet puts in the cart: a piece of the statio-s JSON. */
    public function testBrokenVisitorIdIsRefused(): void
    {
        self::assertSame(400, $this->order('C-1', substr('{"token":"' . self::VISITOR . '","ts":1798154399000}', 0, 64)));
        self::assertSame([], $this->buyers());
    }
}
