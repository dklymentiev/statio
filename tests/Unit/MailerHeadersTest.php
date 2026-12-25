<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Statio\Support\Mailer;

/**
 * Covers the header merge in Mailer::smtp().
 *
 * Regression: lead notifications pass `From: leads@...` via extraHeaders while
 * the mailer already emits `From: SMTP_FROM`. Appending produced two From
 * headers and Gmail bounced every lead email with 550-5.7.1.
 */
final class MailerHeadersTest extends TestCase
{
    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>  $extra
     * @return list<string>
     */
    private function lines(array $headers, array $extra): array
    {
        $m = new ReflectionMethod(Mailer::class, 'headerLines');
        $m->setAccessible(true);
        /** @var list<string> $out */
        $out = $m->invoke(null, $headers, $extra);
        return $out;
    }

    public function testExtraHeaderReplacesDefaultOfSameName(): void
    {
        $lines = $this->lines(
            ['From' => 'noreply@example.com', 'To' => 'jane@example.com'],
            ['From' => 'leads@example.com'],
        );

        $this->assertSame(
            ['From: leads@example.com', 'To: jane@example.com'],
            $lines,
        );
        $this->assertCount(1, array_filter($lines, fn(string $l) => str_starts_with($l, 'From:')));
    }

    public function testReplacementIsCaseInsensitiveAndKeepsPosition(): void
    {
        $lines = $this->lines(
            ['From' => 'noreply@example.com', 'Subject' => 'New lead'],
            ['FROM' => 'leads@example.com'],
        );

        $this->assertSame(
            ['From: leads@example.com', 'Subject: New lead'],
            $lines,
        );
    }

    public function testNewHeaderIsAppended(): void
    {
        $lines = $this->lines(
            ['From' => 'noreply@example.com'],
            ['Reply-To' => 'visitor@example.com'],
        );

        $this->assertSame(
            ['From: noreply@example.com', 'Reply-To: visitor@example.com'],
            $lines,
        );
    }

    public function testHeaderWithControlBytesIsDropped(): void
    {
        $lines = $this->lines(
            ['From' => 'noreply@example.com'],
            ['Reply-To' => "evil@example.com\r\nBcc: victim@example.com"],
        );

        $this->assertSame(['From: noreply@example.com'], $lines);
    }

    public function testInjectedFromDoesNotOverrideTheDefault(): void
    {
        $lines = $this->lines(
            ['From' => 'noreply@example.com'],
            ['From' => "spoof@example.com\nFrom: other@example.com"],
        );

        $this->assertSame(['From: noreply@example.com'], $lines);
    }
}
