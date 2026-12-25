<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Statio\Domain\SecretBox;
use Statio\Services\AuthService;
use Statio\Storage\Database;
use Statio\Storage\InviteRepository;
use Statio\Storage\MagicLinkRepository;
use Statio\Storage\SiteRepository;
use Statio\Support\Config;

/**
 * The first things a new install does, over real HTTP, on a database built by the migrations
 * alone. Do not add missing tables or columns by hand here: their absence is the bug
 * this test is for. Needs a freshly migrated Postgres (DB_* variables) and STATIO_TEST_DB=1.
 */
#[CoversNothing]
final class CleanInstallTest extends TestCase
{
    private const PORT = 8198;

    /** @var resource|null */
    private static $server = null;

    private PDO $db;

    public static function setUpBeforeClass(): void
    {
        if (getenv("STATIO_TEST_DB") !== "1") return;
        $public = dirname(__DIR__, 2) . "/public";
        self::$server = proc_open(
            [PHP_BINARY, "-S", "127.0.0.1:" . self::PORT, "-t", $public, $public . "/index.php"],
            [1 => ["file", "/dev/null", "w"], 2 => ["file", "/dev/null", "w"]],
            $pipes,
        ) ?: null;
        for ($i = 0; $i < 50 && !@fsockopen("127.0.0.1", self::PORT); $i++) usleep(100_000);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) proc_terminate(self::$server);
    }

    protected function setUp(): void
    {
        if (getenv("STATIO_TEST_DB") !== "1") {
            self::markTestSkipped("STATIO_TEST_DB is not set");
        }
        $this->db = Database::connect(Config::fromEnv(null));
        $this->cleanUp();
        $key = str_repeat("a", 64);
        $owner = (int) $this->one("INSERT INTO statio.users (email) VALUES (\"ci-owner@example.com\") RETURNING id");
        (new SiteRepository($this->db, new SecretBox($key), $key))->create("ci-site", "ci-site-guid", "ci-site.example", null, $owner);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->cleanUp();
    }

    private function cleanUp(): void
    {
        $this->db->exec($this->sql("DELETE FROM statio.sites WHERE id = \"ci-site\""));
        $this->db->exec($this->sql("DELETE FROM statio.users WHERE email LIKE \"ci-%@example.com\""));
        $this->db->exec($this->sql("DELETE FROM statio.magic_links WHERE email LIKE \"ci-%@example.com\""));
    }

    private function sql(string $s): string { return strtr($s, ["\"" => "\x27"]); }

    private function one(string $sql): mixed
    {
        return $this->db->query($this->sql($sql))->fetchColumn();
    }

    /** @return array{0:int, 1:string, 2:string} status, body, session cookie */
    private function request(string $path, string $method = "GET", string $body = "", string $cookie = "", string $type = "application/x-www-form-urlencoded"): array
    {
        $html = file_get_contents("http://127.0.0.1:" . self::PORT . $path, false, stream_context_create(["http" => [
            "method" => $method, "header" => ["Content-Type: " . $type, "Cookie: " . $cookie, "User-Agent: Mozilla/5.0 (Macintosh) Safari/605"],
            "content" => $body, "ignore_errors" => true, "follow_location" => 0, "timeout" => 20,
        ]]));
        preg_match("#^HTTP/\S+ (\d+)#", $http_response_header[0], $m);
        preg_match("#" . AuthService::COOKIE_NAME . "=([^;\s]+)#", implode("\n", $http_response_header), $c);
        return [(int) $m[1], (string) $html, $c[1] ?? ""];
    }

    private function assertDashboardOpens(string $session): void
    {
        self::assertNotSame("", $session, "no session cookie");
        [$status, $html] = $this->request("/app", cookie: AuthService::COOKIE_NAME . "=" . $session);
        self::assertSame(200, $status);
        self::assertStringContainsString("ci-site.example", $html);
        self::assertDoesNotMatchRegularExpression("#(Warning|Notice|Fatal error|Deprecated)</b>:#", $html);
    }

    public function testOwnerSignsInByEmailAndSeesTheDashboard(): void
    {
        $csrf = str_repeat("c", 64);
        [$status] = $this->request("/login", "POST", "email=ci-owner%40example.com&_csrf={$csrf}", \Statio\Server\Middleware\CsrfMiddleware::COOKIE_NAME . "={$csrf}");
        self::assertLessThan(400, $status);
        self::assertSame(1, (int) $this->one("SELECT count(*) FROM statio.magic_links WHERE email = \"ci-owner@example.com\""));

        // The token itself only travels by email, so the second half uses a link of its own.
        $token = bin2hex(random_bytes(32));
        (new MagicLinkRepository($this->db))->create($token, "ci-owner@example.com", 600);
        $this->assertDashboardOpens($this->request("/auth/verify/" . $token)[2]);
    }

    public function testInvitedPersonGetsInAndSeesTheDashboard(): void
    {
        $token = bin2hex(random_bytes(32));
        $owner = (int) $this->one("SELECT id FROM statio.users WHERE email = \"ci-owner@example.com\"");
        (new InviteRepository($this->db))->create("ci-site", "ci-viewer@example.com", "viewer", $owner, $token, 3600);
        $this->assertDashboardOpens($this->request("/invite/accept/" . $token)[2]);
    }

    public function testAdClickIsRecorded(): void
    {
        [$status, $body] = $this->request("/api/collect", "POST", json_encode([
            "kind" => "pageview", "site_guid" => "ci-site-guid", "visitor_token" => "ci-visitor", "session_token" => "ci-session",
            "url" => "https://ci-site.example/?gclid=abc&network=g&splc=hero", "path" => "/",
        ], JSON_THROW_ON_ERROR), type: "text/plain");
        self::assertLessThan(300, $status, $body);
        self::assertSame("google_ads/search/hero", $this->one("SELECT concat_ws(\"/\", ad_platform, ad_network, ad_placement) FROM statio.sessions WHERE session_token = \"ci-session\""));
    }
}
