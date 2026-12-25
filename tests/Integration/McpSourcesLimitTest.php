<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Statio\Domain\SecretBox;
use Statio\Server\Controllers\Api\McpController;
use Statio\Server\RequestContext;
use Statio\Services\DashboardService;
use Statio\Storage\Database;
use Statio\Storage\SiteRepository;
use Statio\Support\Config;
use Statio\Support\Logger;

/**
 * get_stats returns the top 20 sources unless sources_limit asks for more, so
 * small referrers (AI assistants, one visit a week) can be counted over a long
 * range in one call. Needs a migrated throwaway Postgres (DB_* variables) and
 * STATIO_TEST_DB=1; everything is rolled back.
 */
#[CoversClass(McpController::class)]
final class McpSourcesLimitTest extends TestCase
{
    private PDO $db;
    private McpController $mcp;

    protected function setUp(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') {
            self::markTestSkipped('STATIO_TEST_DB is not set');
        }
        $this->db = Database::connect(Config::fromEnv(null));
        $this->db->beginTransaction();
        $this->db->exec("ALTER TABLE statio.sessions ADD COLUMN IF NOT EXISTS ad_platform VARCHAR(32),
                         ADD COLUMN IF NOT EXISTS ad_network VARCHAR(32), ADD COLUMN IF NOT EXISTS ad_placement VARCHAR(255)");
        $user = (int) $this->db->query("INSERT INTO statio.users (email) VALUES ('t@example.com') RETURNING id")->fetchColumn();
        $this->db->exec("INSERT INTO statio.sites (id, owner_id, name, domain, guid)
                         VALUES ('t-site', {$user}, 't', 't.example', 't-guid')");
        for ($i = 1; $i <= 25; $i++) {
            $v = $this->db->query("INSERT INTO statio.visitors (site_id, visitor_token) VALUES ('t-site', 'v{$i}') RETURNING id")->fetchColumn();
            $this->db->exec("INSERT INTO statio.sessions (session_token, visitor_id, site_id, is_bot, utm_source, user_agent)
                             VALUES ('s{$i}', {$v}, 't-site', false, 'src{$i}', 'Windows')");
        }
        $key = str_repeat('a', 64);
        $sites = new SiteRepository($this->db, new SecretBox($key), $key);
        $ctx = new RequestContext();
        $ctx->user = ['id' => $user, 'email' => 't@example.com'];
        $this->mcp = new McpController(new DashboardService($this->db, $sites), $sites, $ctx, new Logger('php://memory'));
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    /** @param array<string,mixed> $msg */
    private function rpc(array $msg): array
    {
        $m = new \ReflectionMethod($this->mcp, 'dispatch');
        return $m->invoke($this->mcp, ['jsonrpc' => '2.0', 'id' => 1] + $msg);
    }

    /** @param array<string,mixed> $args */
    private function sources(array $args): array
    {
        $r = $this->rpc(['method' => 'tools/call', 'params' => ['name' => 'get_stats', 'arguments' => ['site_id' => 't-site', 'range' => '24h'] + $args]]);
        self::assertArrayHasKey('result', $r, json_encode($r));
        return $r['result']['structuredContent']['top_sources'];
    }

    public function testDefaultStaysAtTwenty(): void
    {
        self::assertCount(20, $this->sources([]));
    }

    public function testSourcesLimitReturnsEverySource(): void
    {
        self::assertCount(25, $this->sources(['sources_limit' => 100]));
        self::assertCount(5, $this->sources(['sources_limit' => 5]));
    }

    public function testToolListAdvertisesSourcesLimit(): void
    {
        $tools = $this->rpc(['method' => 'tools/list'])['result']['tools'];
        $stats = array_values(array_filter($tools, fn($t) => $t['name'] === 'get_stats'))[0];
        self::assertSame(500, $stats['inputSchema']['properties']['sources_limit']['maximum']);
    }
}
