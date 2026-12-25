<?php

declare(strict_types=1);

namespace Statio\Support;

/**
 * Minimal mailer. Two modes:
 *   - SMTP (if SMTP_HOST is set): native PHP mail() via sendmail is not reliable
 *     across images, so we use a simple SMTP client (STARTTLS + AUTH LOGIN).
 *   - File sink (if SMTP_HOST empty): writes the message to logs/mail.log.
 *     Useful for self-hosted setups without SMTP and for local dev.
 *
 * The mailer does not attempt to be a full MTA. For production with heavy
 * volume, set SMTP_HOST to a transactional provider (Postmark, SES, etc.).
 */
final class Mailer
{
    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
    ) {
    }

    public function send(string $to, string $subject, string $body, array $extraHeaders = []): void
    {
        $host = $this->config->get('SMTP_HOST');
        if ($host === null || $host === '') {
            $this->writeToFile($to, $subject, $body);
            return;
        }

        try {
            $this->smtp($host, $to, $subject, $body, $extraHeaders);
        } catch (\Throwable $e) {
            // Don't block signup if SMTP is flaky -- log and fall back to file.
            $this->logger->warn('mailer.smtp_failed', ['error' => $e->getMessage(), 'to_hash' => Logger::hashPii($to)]);
            $this->writeToFile($to, $subject, $body);
        }
    }

    /**
     * Send a team-invitation email. The template is fixed; only the
     * $inviterDisplayName field is user-controlled, and it's normalized to
     * a safe alphanumeric subset before interpolation. This prevents a
     * compromised (or malicious) webmaster from using invites as a spam
     * delivery vector.
     *
     * The email carries `List-Unsubscribe` so Gmail and friends honor the
     * native Unsubscribe link, and an explicit `$blockUrl` in the body so
     * the recipient can blacklist future invites from this inviter without
     * needing a Statio account.
     */
    public function sendInvite(
        string $to,
        string $inviterDisplayName,
        string $siteDomain,
        string $role,
        string $acceptUrl,
        string $blockUrl,
        ?string $accessUntil = null,
    ): void {
        // Strip anything that isn't a-zA-Z0-9 + common separators + @ so that
        // the inviter can't stuff a plaintext URL, boilerplate, or payload
        // into the email body via their display name.
        $safeName = preg_replace('/[^a-zA-Z0-9\s@.\-_]/u', '', $inviterDisplayName) ?? 'A Statio user';
        $safeName = trim((string) mb_substr($safeName, 0, 64));
        if ($safeName === '') $safeName = 'A Statio user';

        $subject = "Access invitation: {$siteDomain}";
        $access = $accessUntil === null
            ? "with role \"{$role}\"."
            : "as a read-only guest, until {$accessUntil}.\nNo password: to come back later, sign in with this email address.";
        $body = <<<TXT
Hello,

{$safeName} has invited you to view analytics for {$siteDomain} on Statio
{$access}

Accept this invitation:
{$acceptUrl}

This link expires in 7 days.

If you do not know this person or did not expect this invitation, you can
block any further invites from them — no account needed:
{$blockUrl}

If you don't recognize this message at all, just ignore it. No action
needed, and we won't email you about this again.

--
Statio
TXT;

        $this->send($to, $subject, $body, [
            'List-Unsubscribe' => '<' . $blockUrl . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    // ----------------------------------------------------------------------

    /** The file sink is a dev convenience; production uses SMTP. A link that signs in never gets into the log, scripts/sign-in-link.php prints one. */
    private static function withoutKeys(string $body): string
    {
        return (string) preg_replace('#/(auth/verify|invite/accept)/[A-Za-z0-9_\-]+#', '/$1/[REDACTED]', $body);
    }

    private function writeToFile(string $to, string $subject, string $body): void
    {
        $redacted = self::withoutKeys($body);
        $line = sprintf(
            "[%s] TO: %s | SUBJECT: %s\n%s\n---\n",
            (new \DateTimeImmutable())->format('c'),
            $to,
            $subject,
            $redacted,
        );
        $path = __DIR__ . '/../../logs/mail.log';
        @file_put_contents($path, $line, FILE_APPEND);
        $this->logger->info('mailer.wrote_to_file', ['to_hash' => Logger::hashPii($to), 'subject' => $subject]);
    }

    /**
     * Merge caller-supplied headers into the defaults and render them as
     * `Name: value` lines.
     *
     * A caller header REPLACES the default of the same name (case-insensitive,
     * keeping the default's position and spelling). Appending instead produced
     * a second `From:` on lead notifications -- not RFC 5322 compliant, and
     * Gmail rejects such messages outright: 550-5.7.1 "There are multiple From
     * headers".
     *
     * Values containing CR/LF are dropped, not sanitized: a control byte here
     * means a buggy caller, and silently skipping is safer than risking SMTP
     * header injection.
     *
     * @param array<string,string> $headers
     * @param array<string,mixed>  $extraHeaders
     * @return list<string>
     */
    private static function headerLines(array $headers, array $extraHeaders): array
    {
        foreach ($extraHeaders as $name => $value) {
            if (preg_match('/[\r\n]/', (string) $value)) continue;
            $key = (string) $name;
            foreach (array_keys($headers) as $existing) {
                if (strcasecmp((string) $existing, $key) === 0) {
                    $key = (string) $existing;
                    break;
                }
            }
            $headers[$key] = (string) $value;
        }

        // Defaults can carry visitor text too (a lead's name ends up in the
        // Subject), so line breaks there are flattened rather than trusted.
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . preg_replace('/[\r\n]+/', ' ', (string) $value);
        }
        return $lines;
    }

    /**
     * Everything sent after the SMTP `DATA` command, up to and including the
     * terminating "." line (the caller's `$say` adds the final CRLF).
     *
     * The body carries visitor text (lead messages), so it is made safe for
     * DATA here: every line break becomes CRLF and a line starting with "."
     * gets a second one (RFC 5321 4.5.2; the receiving server removes it).
     * Without that, a message line holding only "." ended the mail and the
     * rest ran as SMTP commands on our authenticated session.
     *
     * @param array<string,string> $headers
     * @param array<string,mixed>  $extraHeaders
     */
    private static function dataPayload(array $headers, array $extraHeaders, string $body): string
    {
        $body = (string) preg_replace('/\r\n|\r|\n/', "\r\n", $body);
        $body = (string) preg_replace('/^\./m', '..', $body);

        return implode("\r\n", self::headerLines($headers, $extraHeaders)) . "\r\n\r\n" . $body . "\r\n.";
    }

    private function smtp(string $host, string $to, string $subject, string $body, array $extraHeaders = []): void
    {
        $port = $this->config->int('SMTP_PORT', 587);
        $user = $this->config->get('SMTP_USER', '');
        $pass = $this->config->get('SMTP_PASS', '');
        $from = $this->config->get('SMTP_FROM', 'noreply@localhost');

        // TLS verification on by default. Set SMTP_VERIFY_TLS=false only for
        // in-LAN relays with self-signed certs you control. The magic-link
        // flow is the only auth mechanism -- MITM here means account
        // takeover, so fail closed.
        //
        // SMTP_CERT_HOSTNAME lets us connect to an internal DNS name
        // (e.g. `smtp-relay` in docker) while still verifying the cert under
        // the external public hostname the relay uses. Without this,
        // containers that reach the relay by internal service name would
        // fail peer_name check against a Let's Encrypt cert issued for
        // mail.example.com.
        $verify   = $this->config->bool('SMTP_VERIFY_TLS', true);
        $certHost = $this->config->get('SMTP_CERT_HOSTNAME', $host);
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer'      => $verify,
                'verify_peer_name' => $verify,
                'allow_self_signed'=> !$verify,
                'peer_name'        => $certHost,
            ],
        ]);

        $fp = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            throw new \RuntimeException("smtp connect failed: {$errstr}");
        }
        stream_set_timeout($fp, 10);

        $read = static function () use ($fp): string {
            $out = '';
            while (!feof($fp)) {
                $line = fgets($fp, 1024);
                if ($line === false) break;
                $out .= $line;
                if (isset($line[3]) && $line[3] === ' ') break;
            }
            return $out;
        };
        $say = static function (string $line) use ($fp): void {
            fwrite($fp, $line . "\r\n");
        };

        $read();                                                           // banner
        $say('EHLO statio'); $read();
        $say('STARTTLS');    $read();
        $ok = stream_socket_enable_crypto(
            $fp,
            true,
            STREAM_CRYPTO_METHOD_TLS_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        );
        if (!$ok) {
            throw new \RuntimeException('smtp STARTTLS handshake failed');
        }
        $say('EHLO statio'); $read();

        if ($user !== '') {
            $say('AUTH LOGIN');                            $read();
            $say(base64_encode((string) $user));           $read();
            $say(base64_encode((string) $pass));           $read();
        }

        $say('MAIL FROM:<' . $from . '>');                 $read();
        $say('RCPT TO:<' . $to . '>');                     $read();
        $say('DATA');                                      $read();

        $domain = substr((string) strrchr($from, '@'), 1) ?: 'localhost';
        $messageId = sprintf('<%s.%s@%s>', bin2hex(random_bytes(8)), time(), $domain);

        $headers = [
            'From'         => $from,
            'To'           => $to,
            'Subject'      => $subject,
            'Content-Type' => 'text/plain; charset=UTF-8',
            'MIME-Version' => '1.0',
            'Date'         => date('r'),
            'Message-ID'   => $messageId,
        ];
        $say(self::dataPayload($headers, $extraHeaders, $body));   $read();

        $say('QUIT');                                      $read();
        fclose($fp);

        $this->logger->info('mailer.smtp_sent', ['to_hash' => Logger::hashPii($to), 'subject' => $subject]);
    }
}
