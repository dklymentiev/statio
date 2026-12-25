<?php

declare(strict_types=1);

namespace Statio\Services;

use PDO;
use Statio\Storage\LeadRepository;
use Statio\Support\Config;
use Statio\Support\Logger;
use Statio\Support\Mailer;

/**
 * Notification channel router for new leads.
 *
 * v1 channels:
 *   - Email: From `SMTP_LEADS_FROM` (required when email notifications are
 *     enabled on a site -- no silent fallback), Reply-To set to the lead's
 *     email when syntactically valid so the operator can reply directly
 *     from their inbox. Uses the existing SMTP Mailer.
 *   - Telegram: direct POST to api.telegram.org. Bot token comes from
 *     STATIO_TELEGRAM_BOT_TOKEN in .env. Per-site chat_id is read from
 *     sites.notify_telegram_chat_id.
 *
 * Both channels run independently — failure of one does not block the other.
 * Notified_at is stamped on the lead row whenever any channel succeeds.
 *
 * The dispatcher fetches the lead's session (when present) to surface UTM /
 * referrer / landing page in the message body. Lets the reader answer "where did
 * this person come from" without opening the dashboard.
 */
final class NotificationRouter
{
    public function __construct(
        private readonly LeadRepository $leads,
        private readonly Logger         $logger,
        private readonly Mailer         $mailer,
        private readonly Config         $config,
        private readonly PDO            $db,
    ) {
    }

    /**
     * Dispatch notifications for a new lead. Returns true if at least one
     * channel succeeded.
     *
     * @param array<string,mixed> $lead
     * @param array<string,mixed> $site
     */
    public function dispatch(array $lead, array $site): bool
    {
        if (empty($site['notify_enabled'])) {
            return false;
        }

        $session = !empty($lead['session_id'])
            ? $this->fetchSession((int) $lead['session_id'])
            : null;

        $any = false;

        if (!empty($site['notify_email'])) {
            try {
                $any = $this->sendEmail($lead, $site, $session) || $any;
            } catch (\Throwable $e) {
                $this->logger->error('lead.notify.email_failed', [
                    'lead_id' => (int) $lead['id'],
                    'site_id' => (string) $site['id'],
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        if (!empty($site['notify_telegram_chat_id'])) {
            try {
                $any = $this->sendTelegram($lead, $site, $session) || $any;
            } catch (\Throwable $e) {
                $this->logger->error('lead.notify.telegram_failed', [
                    'lead_id' => (int) $lead['id'],
                    'site_id' => (string) $site['id'],
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        if ($any) {
            $this->leads->markNotified((int) $lead['id']);
        }
        return $any;
    }

    // ------------------------------------------------------------------

    /**
     * @param array<string,mixed> $lead
     * @param array<string,mixed> $site
     * @param array<string,mixed>|null $session
     */
    private function sendEmail(array $lead, array $site, ?array $session): bool
    {
        $to = (string) $site['notify_email'];
        $siteName = (string) ($site['name'] ?? $site['domain'] ?? $site['id']);
        $suspectTag = !empty($lead['is_suspect']) ? '[SUSPECT] ' : '';
        $contactLabel = (string) ($lead['name'] ?? '') !== ''
            ? (string) $lead['name']
            : (string) ($lead['email'] ?? $lead['phone'] ?? 'unknown');

        $subject = $suspectTag . '[' . $siteName . '] New lead: ' . $contactLabel;

        $body = $this->renderTextBody($lead, $site, $session);

        $extraHeaders = [];
        $email = (string) ($lead['email'] ?? '');
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $extraHeaders['Reply-To'] = $email;
        }
        $extraHeaders['From'] = $this->config->required('SMTP_LEADS_FROM');

        $this->mailer->send($to, $subject, $body, $extraHeaders);
        $this->logger->info('lead.notify.email_sent', [
            'lead_id'   => (int) $lead['id'],
            'site_id'   => (string) $site['id'],
            'recipient' => Logger::hashPii($to),
            'suspect'   => !empty($lead['is_suspect']),
        ]);
        return true;
    }

    /**
     * @param array<string,mixed> $lead
     * @param array<string,mixed> $site
     * @param array<string,mixed>|null $session
     */
    private function sendTelegram(array $lead, array $site, ?array $session): bool
    {
        $token = $this->config->get('STATIO_TELEGRAM_BOT_TOKEN', '');
        if ($token === null || $token === '') {
            $this->logger->warn('lead.notify.telegram_missing_token', [
                'lead_id' => (int) $lead['id'],
                'site_id' => (string) $site['id'],
            ]);
            return false;
        }
        $chatId = (string) $site['notify_telegram_chat_id'];

        $text = $this->renderTextBody($lead, $site, $session);

        $payload = http_build_query([
            'chat_id'                   => $chatId,
            'text'                      => $text,
            'disable_web_page_preview'  => 'true',
        ]);
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content'       => $payload,
                'timeout'       => 8,
                'ignore_errors' => true,
            ],
        ]);
        $resp = @file_get_contents("https://api.telegram.org/bot{$token}/sendMessage", false, $ctx);
        $ok = is_string($resp) && str_contains($resp, '"ok":true');
        if (!$ok) {
            $this->logger->warn('lead.notify.telegram_api_failed', [
                'lead_id'  => (int) $lead['id'],
                'site_id'  => (string) $site['id'],
                'response' => is_string($resp) ? mb_substr($resp, 0, 200) : 'null',
            ]);
            return false;
        }
        $this->logger->info('lead.notify.telegram_sent', [
            'lead_id'   => (int) $lead['id'],
            'site_id'   => (string) $site['id'],
            'chat_id'   => $chatId,
            'suspect'   => !empty($lead['is_suspect']),
        ]);
        return true;
    }

    /**
     * Plain-text body shared between email and Telegram. Telegram handles
     * 4096-char messages fine; email has no practical lower limit.
     *
     * @param array<string,mixed> $lead
     * @param array<string,mixed> $site
     * @param array<string,mixed>|null $session
     */
    private function renderTextBody(array $lead, array $site, ?array $session): string
    {
        $siteName  = (string) ($site['name'] ?? $site['domain'] ?? $site['id']);
        $appUrl    = $this->config->required('APP_URL');
        $detailUrl = rtrim($appUrl, '/') . '/app#' . rawurlencode((string) $site['id']) . '/leads/' . (int) $lead['id'];

        $lines = [];
        $lines[] = !empty($lead['is_suspect']) ? '[SUSPECT]' : '';
        $lines[] = 'New lead on ' . $siteName;
        $lines[] = str_repeat('-', 32);
        $lines[] = 'Name:    ' . ($lead['name']    ?? '-');
        $lines[] = 'Email:   ' . ($lead['email']   ?? '-');
        $lines[] = 'Phone:   ' . ($lead['phone']   ?? '-');
        $lines[] = 'Source:  ' . ($lead['source']  ?? '-');
        $lines[] = 'When:    ' . (string) $lead['created_at'];

        $msg = trim((string) ($lead['message'] ?? ''));
        if ($msg !== '') {
            $lines[] = '';
            $lines[] = 'Message:';
            $lines[] = $msg;
        }

        // What the form asked beyond name/email/phone (business, role, team size...) lives in
        // metadata; without it a demo request arrives with only an email.
        $meta = json_decode((string) ($lead['metadata'] ?? ''), true);
        $meta = is_array($meta) ? array_diff_key($meta, ['form' => true]) : [];
        if (!empty($meta)) {
            $lines[] = '';
            $lines[] = 'Details:';
            foreach ($meta as $k => $v) {
                $v = is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $lines[] = '  ' . ucfirst(str_replace('_', ' ', (string) $k)) . ': ' . $v;
            }
        }

        if ($session !== null) {
            $lines[] = '';
            $lines[] = 'Source attribution:';
            $lines[] = '  Landing:   ' . ($session['landing_page'] ?? '-');
            $lines[] = '  Referrer:  ' . ($session['referrer']     ?? '-');
            $utm = array_filter([
                'source'   => $session['utm_source']   ?? null,
                'medium'   => $session['utm_medium']   ?? null,
                'campaign' => $session['utm_campaign'] ?? null,
                'term'     => $session['utm_term']     ?? null,
                'content'  => $session['utm_content']  ?? null,
            ], fn($v) => $v !== null && $v !== '');
            if (!empty($utm)) {
                $lines[] = '  UTM:       ' . http_build_query($utm, '', ' / ');
            }
            if (!empty($session['bot_score'])) {
                $lines[] = '  Bot score: ' . (int) $session['bot_score'];
            }
        } else {
            $lines[] = '';
            $lines[] = '(No session match — lead came from untracked source.)';
        }

        $lines[] = '';
        $lines[] = 'Open in dashboard: ' . $detailUrl;
        $lines[] = '';
        $lines[] = '-- Statio';

        return implode("\n", array_filter($lines, fn($l) => $l !== '' || true));
    }

    /**
     * @return array<string,mixed>|null
     */
    private function fetchSession(int $sessionId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, session_token, landing_page, referrer, referrer_domain,
                    utm_source, utm_medium, utm_campaign, utm_term, utm_content,
                    bot_score, started_at
               FROM statio.sessions WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $sessionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }
}
