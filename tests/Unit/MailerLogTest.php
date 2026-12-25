<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Statio\Support\Mailer;

#[CoversClass(Mailer::class)]
final class MailerLogTest extends TestCase
{
    /** Whoever reads the log could sign in with it. */
    public function testLinksThatSignInAreNotLogged(): void
    {
        $log = (new \ReflectionMethod(Mailer::class, 'withoutKeys'))->invoke(null, "Open https://s.example/auth/verify/aB_1-x\nor https://s.example/invite/accept/Cd_2-y\nbye");
        self::assertSame("Open https://s.example/auth/verify/[REDACTED]\nor https://s.example/invite/accept/[REDACTED]\nbye", $log);
    }
}
