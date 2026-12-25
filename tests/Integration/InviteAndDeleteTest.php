<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Statio\Domain\SecretBox;
use Statio\Server\Middleware\CsrfMiddleware;
use Statio\Services\AuthService;
use Statio\Storage\Database;
use Statio\Storage\InviteRepository;
use Statio\Storage\MagicLinkRepository;
use Statio\Storage\SiteRepository;
use Statio\Support\Config;

/**
 * An owner acts only on their own site, and a deleted site leaves nothing behind. Over real HTTP;
 * needs a freshly migrated Postgres and STATIO_TEST_DB=1.
 */
#[CoversNothing]
final class InviteAndDeleteTest extends TestCase
{
    private const PORT = 8196;

    /** @var resource|null */
    private static $server = null;

    private PDO $db;
    private InviteRepository $invites;
    private string $cookie;

    public static function setUpBeforeClass(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') return;
        $public = dirname(__DIR__, 2) . '/public';
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, '-t', $public, $public . '/index.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        ) ?: null;
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', self::PORT); $i++) usleep(100_000);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) proc_terminate(self::$server);
    }

    protected function setUp(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') {
            self::markTestSkipped('STATIO_TEST_DB is not set');
        }
        $this->db = Database::connect(Config::fromEnv(null));
        $this->cleanUp();
        $key = str_repeat('a', 64);
        $sites = new SiteRepository($this->db, new SecretBox($key), $key);
        foreach (['mine', 'other'] as $name) {
            $owner = (int) $this->one("INSERT INTO statio.users (email) VALUES ('id-{$name}@example.com') RETURNING id");
            $sites->create("id-{$name}", "id-{$name}-guid", "id-{$name}.example", null, $owner);
        }
        $this->invites = new InviteRepository($this->db);

        $token = bin2hex(random_bytes(32));
        (new MagicLinkRepository($this->db))->create($token, 'id-mine@example.com', 600);
        $this->request('GET', '/auth/verify/' . $token, $headers);
        preg_match('#' . AuthService::COOKIE_NAME . '=([^;\s]+)#', implode("\n", $headers), $m);
        $this->cookie = AuthService::COOKIE_NAME . '=' . ($m[1] ?? self::fail('not signed in'));
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->cleanUp();
    }

    private function cleanUp(): void
    {
        foreach (['pageviews', 'events', 'behavior'] as $table) {
            $this->db->exec("DELETE FROM statio.{$table} WHERE site_id LIKE 'id-%'");
        }
        $this->db->exec("DELETE FROM statio.sites WHERE id LIKE 'id-%'");
        $this->db->exec("DELETE FROM statio.users WHERE email LIKE 'id-%@example.com'");
        $this->db->exec("DELETE FROM statio.magic_links WHERE email LIKE 'id-%@example.com'");
    }

    private function one(string $sql): mixed
    {
        return $this->db->query($sql)->fetchColumn();
    }

    private function request(string $method, string $path, ?array &$headers = null): int
    {
        $csrf = str_repeat('c', 64);
        file_get_contents('http://127.0.0.1:' . self::PORT . $path, false, stream_context_create(['http' => [
            'method' => $method, 'content' => '_csrf=' . $csrf, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20,
            'header' => ['Content-Type: application/x-www-form-urlencoded', 'Cookie: ' . CsrfMiddleware::COOKIE_NAME . "={$csrf}; " . ($this->cookie ?? ''), 'User-Agent: Mozilla/5.0 (Macintosh) Safari/605'],
        ]]));
        $headers = $http_response_header;
        preg_match('#^HTTP/\S+ (\d+)#', $headers[0], $m);
        return (int) $m[1];
    }

    private function invite(string $site): int
    {
        $owner = (int) $this->one("SELECT owner_id FROM statio.sites WHERE id = '{$site}'");
        return $this->invites->create($site, 'id-guest@example.com', 'viewer', $owner, bin2hex(random_bytes(32)), 3600)['id'];
    }

    private function pending(string $site): array
    {
        return array_map('intval', array_column($this->invites->listPendingForSite($site), 'id'));
    }

    public function testOwnerRevokesAndResendsTheirOwnInvite(): void
    {
        $id = $this->invite('id-mine');
        self::assertSame(302, $this->request('POST', "/sites/id-mine/team/invites/{$id}/resend"));
        $new = $this->pending('id-mine');
        self::assertCount(1, $new);
        self::assertNotSame($id, $new[0], 'the old link is dead');
        self::assertSame(302, $this->request('POST', "/sites/id-mine/team/invites/{$new[0]}/revoke"));
        self::assertSame([], $this->pending('id-mine'));
    }

    public function testInviteOfAnotherSiteIsOutOfReach(): void
    {
        $id = $this->invite('id-other');
        foreach (['revoke', 'resend'] as $action) {
            $this->request('POST', "/sites/id-mine/team/invites/{$id}/{$action}");
            self::assertSame([$id], $this->pending('id-other'), $action);
        }
        self::assertSame([], $this->pending('id-mine'));
    }

    public function testDeletedSiteTakesItsStatisticsAlongAndNobodyElses(): void
    {
        foreach (['id-mine', 'id-other'] as $site) {
            $visitor = (int) $this->one("INSERT INTO statio.visitors (site_id, visitor_token) VALUES ('{$site}', 'v') RETURNING id");
            $session = (int) $this->one("INSERT INTO statio.sessions (site_id, visitor_id, session_token) VALUES ('{$site}', {$visitor}, 's') RETURNING id");
            $this->db->exec("INSERT INTO statio.pageviews (site_id, session_id, url) VALUES ('{$site}', {$session}, 'https://x.example/')");
            $this->db->exec("INSERT INTO statio.events (site_id, session_id, event_type) VALUES ('{$site}', {$session}, 'click')");
            $this->db->exec("INSERT INTO statio.behavior (site_id, session_id, clicks) VALUES ('{$site}', {$session}, 1)");
        }
        $this->request('POST', '/sites/id-other/delete');
        $this->request('POST', '/sites/id-mine/delete');
        foreach (['sessions', 'pageviews', 'events', 'behavior'] as $table) {
            self::assertSame('id-other', $this->one("SELECT string_agg(site_id, ',') FROM statio.{$table} WHERE site_id LIKE 'id-%'"), $table);
        }
    }
}
