<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use PDO;
use Statio\Server\Middleware\AuthMiddleware;
use Statio\Server\RequestContext;
use Statio\Services\ReportService;
use Statio\Storage\SiteRepository;
use Statio\Storage\UserRepository;
use Statio\Support\Csv;
use Statio\Support\GuestAccess;

/** The admin: one page, and the reports it asks for as JSON. A guest of a site gets the few of GuestAccess, without results. */
final class AppController
{
    private const REPORTS = ['overview', 'sources', 'tags', 'pages', 'pageDays', 'flow', 'siteFlow', 'countries', 'inARow', 'visitList', 'outcomes', 'events', 'ownSteps', 'eventList', 'outbound', 'stepChoices', 'visitCounts', 'visitCard', 'traffic', 'automation', 'longest', 'leadCard'];
    private const SETTINGS = ['cards', 'order', 'rows', 'site', 'period', 'steps', 'zone'];

    public function __construct(
        private readonly PDO $db,
        private readonly AuthMiddleware $auth,
        private readonly RequestContext $context,
        private readonly SiteRepository $sites,
        private readonly UserRepository $users,
    ) {}

    public function shell(): void
    {
        $this->auth->requireAuth();
        header('Cache-Control: no-store');
        $boot = $this->boot();
        require __DIR__ . '/../../dashboard/app/shell.php';
    }

    /** What the frame knows from the start. The settings name their site, a report has it in its address. */
    public function boot(?string $settingsOf = null, bool $settings = false): array
    {
        $guest = $this->guestSites();
        $boot = [
            'sites'    => array_map(static fn(array $s): array => ['id' => $s['id'], 'domain' => $s['domain']] + (isset($guest[$s['id']]) ? ['guest' => true] : []), $this->sites->listForUser($this->context->userId(), $this->context->isSuperAdmin, guests: true)),
            'settings' => (object) $this->users->settings($this->context->userId()),
            'periods'  => array_keys(ReportService::PERIODS),
            'csrf'     => $GLOBALS['csrf_token'] ?? '',
            'guest'    => $this->context->isGuestOnly,
        ];
        if (!$settings) return $boot;
        header('Cache-Control: no-store');
        return $boot + ['view' => 'settings', 'admin' => $this->context->isSuperAdmin] + ($settingsOf === null ? [] : ['site' => $settingsOf]);
    }

    public function data(string $report): void
    {
        if (!$this->context->isLoggedIn()) {
            $this->json(401, ['error' => 'signed out']);
            return;
        }
        $site = (string) ($_GET['site'] ?? '');
        $mine = array_column($this->sites(), 'domain', 'id');
        if ($report === 'leads') {
            [$leads, $error] = $this->leads($mine);
            $this->json($error ?? 200, $error === null ? ['meta' => null, 'data' => $leads] : ['error' => 'not found']);
            return;
        }
        $guest = $this->guestSites();
        // All sites are all of one's own; those one is only a guest of are read together when there are no others.
        $all = $site === 'all' ? array_map(strval(...), array_keys($mine ?: $guest)) : [];
        $asGuest = isset($guest[$site]) || ($site === 'all' && $mine === []);
        $known = $site === 'all' ? $all !== [] : isset($mine[$site]) || $asGuest;
        if ($report !== 'sites' && (!in_array($report, self::REPORTS, true) || !$known || ($asGuest && !GuestAccess::reads($report)))) {
            $this->json(404, ['error' => 'not found']);
            return;
        }
        $period = (string) ($_GET['period'] ?? '');
        $zone = (string) ($_GET['tz'] ?? 'UTC');
        if (!array_key_exists($period, ReportService::PERIODS) || !self::isZone($zone)) {
            $this->json(400, ['error' => 'unknown period or time zone']);
            return;
        }
        if ($report === 'sites') {
            $list = ReportService::everySite($this->db, $mine + $guest, $period, new \DateTimeZone($zone));
            $list['data'] = array_map(static fn(array $s): array => isset($guest[$s['id']]) ? GuestAccess::totals($s) : $s, $list['data']);
            $this->json(200, $list);
            return;
        }
        $steps = json_decode((string) ($_GET['steps'] ?? ''), true);
        if ($report === 'ownSteps' && !ReportService::areSteps($steps)) {
            $this->json(400, ['error' => 'unknown steps']);
            return;
        }
        $label = (string) ($_GET['label'] ?? 'person');
        if ($report === 'visitList' && !in_array($label, ['person', 'likely', 'unclear', 'automation'], true)) {
            $this->json(400, ['error' => 'unknown label']);
            return;
        }
        $service = ReportService::forPeriod($this->db, $all ?: $site, $period, new \DateTimeZone($zone));
        $data = match ($report) {
            'flow'      => $service->flow((string) ($_GET['page'] ?? '')),
            'ownSteps'  => $service->ownSteps($steps),
            'eventList' => $service->eventList((string) ($_GET['event'] ?? '')),
            'visitList' => $service->visitList($label, min(100, max(1, (int) ($_GET['limit'] ?? 100))), max(0, (int) ($_GET['offset'] ?? 0))),
            'visitCard' => $service->visitCard((int) ($_GET['id'] ?? 0)),
            'leadCard'  => $service->leadCard((int) ($_GET['id'] ?? 0)),
            default     => $service->$report(),
        };
        if ($data === null) {
            $this->json(404, ['error' => 'not found']);
            return;
        }
        $this->json(200, ['meta' => $service->meta(), 'data' => $asGuest ? GuestAccess::totals($data) : $data]);
    }

    /** The same leads as a file: those that are on the page, by the same choice. */
    public function leadsCsv(): void
    {
        $this->auth->requireAuth();
        $mine = array_column($this->sites(), 'domain', 'id');
        [$leads, $error] = $this->leads($mine);
        if ($error !== null) {
            http_response_code($error);
            return;
        }
        $source = (string) ($_GET['source'] ?? '');
        $visit = (string) ($_GET['visit'] ?? 'all');
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="leads-' . date('Ymd-His') . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['created_at', 'site', 'name', 'email', 'phone', 'source', 'is_suspect', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'referrer_domain', 'landing_page', 'message', 'lead_id'], escape: '');
        foreach ($leads as $l) {
            if (($source !== '' && $l['source'] !== $source) || ($visit !== 'all' && ($l['visit'] !== null) !== ($visit === 'yes')) || (!empty($_GET['clean']) && $l['suspect'])) continue;
            fputcsv($out, array_map(Csv::cell(...), [$l['at'], $mine[$l['site']], $l['name'], $l['email'], $l['phone'], $l['source'], (int) $l['suspect'], $l['utm_source'], $l['utm_medium'], $l['utm_campaign'], $l['utm_term'], $l['referrer_domain'], $l['landing_page'], $l['message'], $l['id']]), escape: '');
        }
        fclose($out);
    }

    /** @return array{?list<array<string,mixed>>, ?int} the leads of a site or of all one's own, or the status of the refusal */
    private function leads(array $mine): array
    {
        $site = (string) ($_GET['site'] ?? '');
        $period = (string) ($_GET['period'] ?? '');
        $zone = (string) ($_GET['tz'] ?? 'UTC');
        if ($site !== 'all' && !isset($mine[$site])) return [null, 404];
        if (!array_key_exists($period, ReportService::PERIODS) || !self::isZone($zone)) return [null, 400];
        return [ReportService::leads($this->db, $site === 'all' ? array_map(strval(...), array_keys($mine)) : [$site], $period, new \DateTimeZone($zone)), null];
    }

    public function saveSettings(): void
    {
        if (!$this->context->isLoggedIn()) {
            $this->json(401, ['error' => 'signed out']);
            return;
        }
        $raw = (string) ($_POST['settings'] ?? '');
        $changes = strlen($raw) <= 20000 ? json_decode($raw, true, 5) : null;
        if (!is_array($changes) || $changes === [] || array_diff(array_keys($changes), self::SETTINGS) !== []) {
            $this->json(400, ['error' => 'unknown settings']);
            return;
        }
        // An empty zone is that of the browser.
        if (array_key_exists('zone', $changes) && $changes['zone'] !== '' && !(is_string($changes['zone']) && self::isZone($changes['zone']))) {
            $this->json(400, ['error' => 'unknown time zone']);
            return;
        }
        $this->users->saveSettings($this->context->userId(), $changes);
        $this->json(200, ['ok' => true]);
    }

    private static function isZone(string $name): bool
    {
        return in_array($name, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true);
    }

    /** @return array<string,string> the domains of the sites one is only a guest of, by id */
    private function guestSites(): array
    {
        if ($this->context->isSuperAdmin) return [];
        $ids = $this->sites->guestSiteIds($this->context->userId());
        return $ids === [] ? [] : array_intersect_key(array_column($this->sites->listForUser($this->context->userId(), guests: true), 'domain', 'id'), array_flip($ids));
    }

    /** @return list<array<string,mixed>> without those one is only a guest of */
    private function sites(): array
    {
        return $this->sites->listForUser($this->context->userId(), $this->context->isSuperAdmin);
    }

    private function json(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
