<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use Statio\Domain\TokenGenerator;
use Statio\Server\Middleware\AuthMiddleware;
use Statio\Server\RequestContext;
use Statio\Services\SiteManagementService;
use Statio\Storage\SiteRepository;

final class SiteController
{
    public function __construct(
        private readonly SiteManagementService $sites,
        private readonly RequestContext $context,
        private readonly AuthMiddleware $auth,
        private readonly SiteRepository $repo,
        private readonly TokenGenerator $tokens,
    ) {
    }

    /** GET /sites */
    public function index(): void
    {
        $this->auth->requireAuth();
        $list = $this->repo->listForUser($this->context->userId(), $this->context->isSuperAdmin);
        require __DIR__ . '/../../dashboard/views/sites/index.php';
    }

    /** GET /sites/new */
    public function newForm(): void
    {
        $this->auth->requireAuth();
        $error = $_GET['error'] ?? null;
        require __DIR__ . '/../../dashboard/views/sites/new.php';
    }

    /** POST /sites */
    public function create(): void
    {
        $this->auth->requireAuth();
        $domain = (string) ($_POST['domain'] ?? '');
        $name   = trim((string) ($_POST['name'] ?? '')) ?: null;

        try {
            $site = $this->sites->create($this->context->userId(), $domain, $name);
        } catch (\InvalidArgumentException) {
            header('Location: /sites/new?error=invalid_domain');
            return;
        } catch (\Throwable) {
            header('Location: /sites/new?error=server');
            return;
        }

        header('Location: /sites/' . urlencode($site['id']));
    }

    /** GET /sites/{id} */
    public function show(string $id): void
    {
        $this->auth->requireAuth();
        $all = $this->repo->listForUser($this->context->userId(), $this->context->isSuperAdmin);
        $site = null;
        foreach ($all as $s) {
            if ($s['id'] === $id) { $site = $s; break; }
        }
        if ($site === null) {
            http_response_code(404);
            echo 'site not found';
            return;
        }
        $snippet = $this->sites->scriptSnippet($site['guid']);

        $secretFetch = $this->repo->getApiSecretForVerify($id);
        $hasSecret = $secretFetch['secret'] !== null;
        $secretVersion = $secretFetch['version'];
        $previousActive = $secretFetch['previous_secret'] !== null;

        $isOwner = $this->repo->userRoleForSite($this->context->userId(), $id) === 'owner';
        $canManage = $isOwner || $this->context->isSuperAdmin;

        // A secret that has just been made, see rotateSecret(). It is shown one time.
        $revealedSecret = $canManage ? ($_COOKIE['statio_secret_once'] ?? null) : null;
        if (isset($_COOKIE['statio_secret_once'])) $this->secretOnce($id, '', time() - 3600);

        require __DIR__ . '/../../dashboard/views/sites/show.php';
    }

    /** POST /sites/{id}/delete */
    public function delete(string $id): void
    {
        $this->auth->requireAuth();
        $this->sites->deleteOwned($this->context->userId(), $id);
        header('Location: /sites');
    }

    /**
     * POST /sites/{id}/notifications — update per-site lead notification
     * config (email recipient, Telegram chat_id, master toggle). Only
     * owners or super-admins can change these.
     */
    public function updateNotifications(string $id): void
    {
        $this->auth->requireAuth();

        $role = $this->repo->userRoleForSite($this->context->userId(), $id);
        if ($role !== 'owner' && !$this->context->isSuperAdmin) {
            http_response_code(404);
            return;
        }

        $email   = trim((string) ($_POST['notify_email']           ?? ''));
        $chatId  = trim((string) ($_POST['notify_telegram_chat_id'] ?? ''));
        $enabled = isset($_POST['notify_enabled']);

        // Light validation. Empty strings disable the channel; an
        // invalid email is rejected outright so the user notices.
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            header('Location: /sites/' . urlencode($id) . '?notice=bad_email');
            return;
        }
        if ($chatId !== '' && !preg_match('/^-?\d{1,20}$/', $chatId)) {
            header('Location: /sites/' . urlencode($id) . '?notice=bad_chat_id');
            return;
        }

        // Leads carry text of strangers: they are mailed only to people of the site, who signed in with the
        // address, or anybody with an account could mail anybody. An address set before stays.
        if ($email !== '' && !$this->context->isSuperAdmin
            && strcasecmp($email, (string) ($this->repo->findById($id)['notify_email'] ?? '')) !== 0
            && !in_array(strtolower($email), array_map(static fn(array $m): string => strtolower((string) $m['email']), $this->repo->listMembers($id)), true)) {
            header('Location: /sites/' . urlencode($id) . '?notice=not_a_member');
            return;
        }

        $this->repo->updateNotificationConfig(
            $id,
            $email   === '' ? null : $email,
            $chatId  === '' ? null : $chatId,
            $enabled,
        );

        header('Location: /sites/' . urlencode($id) . '?notice=notifications_saved');
    }

    private function secretOnce(string $id, string $value, int $until): void
    {
        setcookie('statio_secret_once', $value, [
            'expires'  => $until,
            'path'     => '/sites/' . urlencode($id),
            'secure'   => !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    /**
     * POST /sites/{id}/api-secret — generate (first time) or rotate the
     * HMAC secret used by /api/ingest/server. The plaintext goes to the
     * next show() in a short cookie, which show() clears.
     */
    public function rotateSecret(string $id): void
    {
        $this->auth->requireAuth();

        // Only owners / super-admin.
        $role = $this->repo->userRoleForSite($this->context->userId(), $id);
        if ($role !== 'owner' && !$this->context->isSuperAdmin) {
            http_response_code(404);
            return;
        }

        $newSecret = $this->tokens->generate(32);
        $existing = $this->repo->getApiSecretForVerify($id);
        if ($existing['secret'] === null) {
            $this->repo->setApiSecret($id, $newSecret);
        } else {
            $this->repo->rotateApiSecret($id, $newSecret);
        }

        // Shown by the page the browser is sent to. Answered here, it would be made once more by loading the
        // page again: Safari repeats the form without asking, and the shop's server would be refused a day later.
        $this->secretOnce($id, $newSecret, time() + 120);
        header('Location: /sites/' . urlencode($id) . '#api-secret');
    }
}
