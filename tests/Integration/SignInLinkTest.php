<?php

declare(strict_types=1);

namespace Statio\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Statio\Storage\Database;
use Statio\Storage\MagicLinkRepository;
use Statio\Support\Config;

/** Without a mail server scripts/sign-in-link.php is the only way in: the logs never hold a link. */
#[CoversNothing]
final class SignInLinkTest extends TestCase
{
    private const EMAIL = 'first.owner@example.com';

    protected function setUp(): void
    {
        if (getenv('STATIO_TEST_DB') !== '1') self::markTestSkipped('STATIO_TEST_DB is not set');
    }

    protected function tearDown(): void
    {
        if (getenv('STATIO_TEST_DB') === '1') $this->forget();
    }

    private function forget(): void
    {
        $db = Database::connect(Config::fromEnv(null));
        foreach (['magic_links', 'users'] as $table) {
            $db->prepare("DELETE FROM statio.{$table} WHERE email = ?")->execute([self::EMAIL]);
        }
    }

    /** @return array{0:int, 1:string} */
    private function ask(string $argument): array
    {
        exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/../../scripts/sign-in-link.php') . ' ' . escapeshellarg($argument) . ' 2>/dev/null', $out, $code);
        return [$code, implode("\n", $out)];
    }

    public function testTheLinkOpensOnceForANewPerson(): void
    {
        $this->forget();
        [$code, $link] = $this->ask(' First.Owner@example.com ');
        self::assertSame(0, $code);
        self::assertMatchesRegularExpression('#^' . preg_quote((string) getenv('APP_URL'), '#') . '/auth/verify/[A-Za-z0-9_\-]{40,}$#', $link);

        $db = Database::connect(Config::fromEnv(null));
        $known = $db->prepare('SELECT count(*) FROM statio.users WHERE email = ?');
        $known->execute([self::EMAIL]);
        self::assertSame(1, (int) $known->fetchColumn(), 'closed signup lets in only somebody who is known');

        $links = new MagicLinkRepository($db);
        $token = basename($link);
        self::assertSame([self::EMAIL, null], [$links->consume($token), $links->consume($token)]);
    }

    public function testWhatIsNotAnAddressIsRefused(): void
    {
        self::assertSame([1, ''], $this->ask('nobody'));
    }
}
