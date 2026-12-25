<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Statio\Domain\IpMasker;
use Statio\Services\CheckoutService;
use Statio\Storage\AuditRepository;
use Statio\Storage\IngestCounters;
use Statio\Storage\RateLimitRepository;
use Statio\Storage\SiteRepository;
use Statio\Support\Logger;

/**
 * Validation-layer tests for CheckoutService::handle(). All cases here
 * short-circuit BEFORE any DB query (the body cap, JSON parse, site_guid
 * shape, event_type whitelist, and field-validation checks all run before
 * SiteRepository::findByGuid). The stub PDO is therefore never asked to
 * prepare or execute anything.
 *
 * DB-backed paths (site lookup match, rate-limit increment, daily/hourly
 * caps, idempotency dedup, full happy-path insert) are smoke-tested live
 * against the deployed instance via curl; they require a transactional
 * Postgres fixture which is out of scope for this suite.
 */
#[CoversClass(CheckoutService::class)]
final class CheckoutServiceTest extends TestCase
{
    private function service(): CheckoutService
    {
        $pdo        = $this->createStub(PDO::class);
        // Real PDO with ERRMODE_EXCEPTION throws PDOException from prepare() on
        // failure. Configure the stub the same way so tests that reach the DB
        // get a PDOException (not a PHP Error from calling execute() on false).
        $pdo->method('prepare')->willThrowException(new \PDOException('stub: no real DB'));
        $logger     = new Logger('php://memory');
        $testKey    = str_repeat('a', 64);
        $sites      = new SiteRepository($pdo, new \Statio\Domain\SecretBox($testKey), $testKey);
        $rateLimits = new RateLimitRepository($pdo);
        $counters   = new IngestCounters($pdo);
        $audit      = new AuditRepository($pdo);

        return new CheckoutService(
            db:                $pdo,
            sites:             $sites,
            rateLimits:        $rateLimits,
            counters:          $counters,
            audit:             $audit,
            ipMasker:          new IpMasker(),
            logger:            $logger,
            rateBlock:         120,
            privacyTruncateIp: true,
        );
    }

    /** Build a minimal-valid payload, then override fields per test. */
    private function payload(array $override = []): string
    {
        $base = [
            'site_guid'  => 'st_test123',
            'event_type' => 'purchase',
            'order_id'   => 'ORD-1',
            'value'      => 100.00,
            'currency'   => 'USD',
            'items'      => 1,
        ];
        return json_encode(array_merge($base, $override));
    }

    #[Test]
    public function rejects_body_too_large(): void
    {
        $big = str_repeat('a', CheckoutService::MAX_BODY_BYTES + 1);
        $r = $this->service()->handle($big, '1.2.3.4', 'UA');
        self::assertSame(413, $r['status']);
        self::assertFalse($r['body']['ok']);
    }

    #[Test]
    public function rejects_bad_json(): void
    {
        $r = $this->service()->handle('not-json{{', '1.2.3.4', 'UA');
        self::assertSame(400, $r['status']);
        self::assertSame('bad json', $r['body']['error']);
    }

    #[Test]
    public function rejects_non_object_payload(): void
    {
        $r = $this->service()->handle('"a string"', '1.2.3.4', 'UA');
        self::assertSame(400, $r['status']);
    }

    #[Test]
    public function rejects_missing_site_guid(): void
    {
        $r = $this->service()->handle('{}', '1.2.3.4', 'UA');
        self::assertSame(400, $r['status']);
        self::assertSame('missing site_guid', $r['body']['error']);
    }

    #[Test]
    public function rejects_oversized_site_guid(): void
    {
        $r = $this->service()->handle(
            $this->payload(['site_guid' => str_repeat('a', 65)]),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
    }

    #[Test]
    public function rejects_unknown_event_type(): void
    {
        $r = $this->service()->handle(
            $this->payload(['event_type' => 'pageview']),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
        self::assertSame('invalid event_type', $r['body']['error']);
    }

    #[Test]
    public function accepts_checkout_start_without_event_type_specifics(): void
    {
        // checkout_start must pass the event_type whitelist check and advance
        // to the DB site lookup. The stub throws PDOException from prepare()
        // (matching real PDO behaviour under ERRMODE_EXCEPTION). If
        // checkout_start were rejected at the event_type check, handle() would
        // return a 400 before touching the DB and no exception would be thrown,
        // which would fail this test.
        $this->expectException(\PDOException::class);
        $this->service()->handle(
            $this->payload(['event_type' => 'checkout_start', 'order_id' => '']),
            '1.2.3.4',
            'UA',
        );
    }

    #[Test]
    public function purchase_requires_order_id(): void
    {
        $r = $this->service()->handle(
            $this->payload(['order_id' => '']),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
        self::assertSame('missing order_id', $r['body']['error']);
    }

    #[Test]
    public function rejects_order_id_with_bad_chars(): void
    {
        $r = $this->service()->handle(
            $this->payload(['order_id' => 'ORD;DROP TABLE']),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
        self::assertSame('invalid order_id', $r['body']['error']);
    }

    #[Test]
    public function rejects_order_id_too_long(): void
    {
        $r = $this->service()->handle(
            $this->payload(['order_id' => str_repeat('a', 129)]),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
    }

    #[Test]
    public function rejects_non_numeric_value(): void
    {
        $r = $this->service()->handle(
            $this->payload(['value' => 'free']),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
        self::assertSame('invalid value', $r['body']['error']);
    }

    #[Test]
    public function rejects_negative_value(): void
    {
        $r = $this->service()->handle(
            $this->payload(['value' => -5]),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
        self::assertSame('value out of range', $r['body']['error']);
    }

    #[Test]
    public function rejects_value_above_max(): void
    {
        $r = $this->service()->handle(
            $this->payload(['value' => CheckoutService::MAX_VALUE + 1]),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
    }

    #[Test]
    public function rejects_invalid_currency_charset(): void
    {
        $r = $this->service()->handle(
            $this->payload(['currency' => 'US$']),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
        self::assertSame('invalid currency', $r['body']['error']);
    }

    #[Test]
    public function rejects_currency_wrong_length(): void
    {
        $r = $this->service()->handle(
            $this->payload(['currency' => 'USDD']),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
    }

    #[Test]
    public function rejects_negative_items(): void
    {
        $r = $this->service()->handle(
            $this->payload(['items' => -1]),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
        self::assertSame('items out of range', $r['body']['error']);
    }

    #[Test]
    public function rejects_items_above_max(): void
    {
        $r = $this->service()->handle(
            $this->payload(['items' => CheckoutService::MAX_ITEMS + 1]),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
    }

    #[Test]
    public function rejects_items_non_integer_string(): void
    {
        $r = $this->service()->handle(
            $this->payload(['items' => '1.5']),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
        self::assertSame('invalid items', $r['body']['error']);
    }

    #[Test]
    public function rejects_visitor_token_with_bad_chars(): void
    {
        $r = $this->service()->handle(
            $this->payload(['visitor_token' => 'inva lid token!']),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
        self::assertSame('invalid visitor_token', $r['body']['error']);
    }

    #[Test]
    public function rejects_visitor_token_too_long(): void
    {
        $r = $this->service()->handle(
            $this->payload(['visitor_token' => str_repeat('a', 65)]),
            '1.2.3.4',
            'UA',
        );
        self::assertSame(400, $r['status']);
    }
}
