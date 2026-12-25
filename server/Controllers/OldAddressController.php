<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use PDO;
use Statio\Server\Middleware\AuthMiddleware;
use Statio\Server\RequestContext;
use Statio\Storage\SiteRepository;

/** The addresses of the admin before 0.19.0. They are in bookmarks and in the mails about leads, so each opens the same thing in the new one. */
final class OldAddressController
{
    public const VIEWS = [
        '' => '', 'pages' => 'pages', 'sources' => 'sources', 'attribution' => 'sources', 'keywords' => 'sources',
        'events' => 'results', 'conversions' => 'results', 'funnel' => 'results', 'sessions' => 'visits', 'leads' => 'leads',
        'visitors' => 'traffic', 'audience' => 'traffic', 'bots' => 'traffic', 'behavior' => 'traffic', 'live' => 'visits',
    ];
    private const ONE = ['leads' => ['statio.leads', 'leads'], 'session' => ['statio.sessions', 'visits']];

    public function __construct(
        private readonly PDO $db,
        private readonly AuthMiddleware $auth,
        private readonly RequestContext $context,
        private readonly SiteRepository $sites,
    ) {
    }

    public function view(string $view = ''): void
    {
        $this->auth->requireAuth();
        if ($view === 'export.csv') $view = 'leads';
        if (!isset(self::VIEWS[$view])) {
            $this->notFound();
            return;
        }
        $site = is_string($_GET['site'] ?? null) ? $_GET['site'] : '';
        $this->go($this->mine($site, guests: true) ? $site : '', self::VIEWS[$view]);
    }

    /** One lead or one visit: the new address names its site too. */
    public function one(string $what, string $id): void
    {
        $this->auth->requireAuth();
        [$table, $view] = self::ONE[$what];
        $find = $this->db->prepare("SELECT site_id FROM {$table} WHERE id = ?");
        $find->execute([(int) $id]);
        $site = (string) $find->fetchColumn();
        $this->mine($site) ? $this->go($site, $view, (int) $id) : $this->notFound();
    }

    private function mine(string $site, bool $guests = false): bool
    {
        return in_array($site, array_column($this->sites->listForUser($this->context->userId(), $this->context->isSuperAdmin, guests: $guests), 'id'), true);
    }

    private function go(string $site, string $view, ?int $id = null): void
    {
        $place = implode('/', array_filter([$site === '' && $view !== '' ? 'all' : rawurlencode($site), $view, (string) $id], static fn(string $p): bool => $p !== ''));
        header('Location: /app' . ($place === '' ? '' : '#' . $place));
    }

    private function notFound(): void
    {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'not found']);
    }
}
