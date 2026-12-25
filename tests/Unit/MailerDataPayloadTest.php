<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Statio\Support\Mailer;

/**
 * Covers what Mailer::smtp() writes after `DATA`.
 *
 * Regression: lead notifications put visitor-supplied text (the lead's
 * message, and its name in the Subject) into the DATA block unescaped. A
 * message line holding only "." ended the mail early and everything after it
 * ran as SMTP commands on the authenticated leads mailbox; CR/LF in the name
 * added headers.
 */
final class MailerDataPayloadTest extends TestCase
{
    private const DEFAULTS = [
        'From'    => 'leads@example.com',
        'To'      => 'owner@example.com',
        'Subject' => 'New lead',
    ];

    /**
     * @param array<string,string> $headers
     */
    private function payload(string $body, array $headers = self::DEFAULTS): string
    {
        $m = new ReflectionMethod(Mailer::class, 'dataPayload');
        $m->setAccessible(true);
        /** @var string $out */
        $out = $m->invoke(null, $headers, [], $body);
        return $out;
    }

    /** @return list<string> */
    private function lines(string $payload): array
    {
        return preg_split('/\r\n|\r|\n/', $payload) ?: [];
    }

    public function testLoneDotLineCannotEndTheMessageEarly(): void
    {
        $body = "Hello\r\n.\r\nMAIL FROM:<spam@example.com>\r\nRCPT TO:<victim@example.com>\r\nDATA";
        $lines = $this->lines($this->payload($body));

        $this->assertSame('.', end($lines), 'the terminator is still the last line');
        $this->assertCount(1, array_keys($lines, '.', true), 'no other line is a bare dot');
    }

    public function testBareLfDotLineIsNeutralisedToo(): void
    {
        $lines = $this->lines($this->payload("a\n.\nQUIT\r.\rRSET"));

        $this->assertCount(1, array_keys($lines, '.', true));
    }

    public function testOnlyCrlfLineBreaksReachTheServer(): void
    {
        $payload = $this->payload("one\ntwo\rthree\r\nfour");

        $this->assertDoesNotMatchRegularExpression('/\r(?!\n)|(?<!\r)\n/', $payload);
        $this->assertStringContainsString("one\r\ntwo\r\nthree\r\nfour\r\n.", $payload);
    }

    public function testLinesStartingWithADotAreDotStuffed(): void
    {
        $payload = $this->payload(".hidden\nvisible\n..two");

        $this->assertStringContainsString("\r\n\r\n..hidden\r\nvisible\r\n...two\r\n.", $payload);
    }

    public function testSubjectWithLineBreaksCannotAddHeaders(): void
    {
        $headers = self::DEFAULTS;
        $headers['Subject'] = "New lead: Eve\r\nBcc: victim@example.com\nX-Evil: 1";
        $head = explode("\r\n\r\n", $this->payload('body', $headers), 2)[0];

        foreach (explode("\r\n", $head) as $line) {
            $this->assertMatchesRegularExpression('/^(From|To|Subject): /', $line);
        }
        $this->assertStringContainsString('Subject: New lead: Eve Bcc: victim@example.com X-Evil: 1', $head);
    }

    public function testOrdinaryMessageIsUnchangedApartFromLineEndings(): void
    {
        $payload = $this->payload("Name: Eve\r\n\r\nMessage:\r\nHi, can we talk? It costs $5.00.");

        $this->assertSame(
            "From: leads@example.com\r\nTo: owner@example.com\r\nSubject: New lead\r\n\r\n"
            . "Name: Eve\r\n\r\nMessage:\r\nHi, can we talk? It costs $5.00.\r\n.",
            $payload,
        );
    }
}
