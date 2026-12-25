<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Statio\Services\NotificationRouter;
use Statio\Support\Config;

/** The link in the message about a new lead must open that lead in the admin. */
final class LeadLinkTest extends TestCase
{
    public function testTheMessageLeadsToTheLeadItself(): void
    {
        $class = new \ReflectionClass(NotificationRouter::class);
        $router = $class->newInstanceWithoutConstructor();
        $class->getProperty('config')->setValue($router, new Config(['APP_URL' => 'https://stat.example/']));
        $text = $class->getMethod('renderTextBody')->invoke($router, ['id' => 7, 'name' => 'A', 'source' => 'form', 'created_at' => '2026-12-25'], ['id' => 'my-site', 'domain' => 'my.example'], null);
        self::assertStringContainsString('https://stat.example/app#my-site/leads/7', $text);
    }
}
