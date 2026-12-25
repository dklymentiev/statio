<?php

declare(strict_types=1);

namespace Statio\Server\Controllers;

use Statio\Domain\ClientIp;
use Statio\Services\CollectService;

/**
 * Thin HTTP edge: parses input, calls CollectService, writes JSON response.
 */
final class CollectController
{
    /** Hard cap on collector payloads. Defense-in-depth above the nginx limit. */
    private const MAX_BODY_BYTES = 65536;

    public function __construct(private readonly CollectService $service)
    {
    }

    public function collect(): void
    {
        $payload = $this->readJson();
        if ($payload === null) return;
        $ip = ClientIp::resolve();
        $ua = $this->userAgent();

        $result = $this->service->recordPageview($payload, $ip, $ua);
        $this->respond($result);
    }

    public function event(): void
    {
        $payload = $this->readJson();
        if ($payload === null) return;
        $ip = ClientIp::resolve();
        $ua = $this->userAgent();

        $result = $this->service->recordEvent($payload, $ip, $ua);
        $this->respond($result);
    }

    public function behavior(): void
    {
        $payload = $this->readJson();
        if ($payload === null) return;
        $ip = ClientIp::resolve();
        $ua = $this->userAgent();

        $result = $this->service->recordBehavior($payload, $ip, $ua);
        $this->respond($result);
    }

    /** Truncate at 512 bytes -- matches the noscript /t.gif path. */
    private function userAgent(): ?string
    {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        return $ua === null ? null : mb_substr((string) $ua, 0, 512);
    }

    // ---- Helpers -------------------------------------------------------

    /**
     * Returns parsed JSON body, or null if oversized (response already sent).
     * Empty body parses to an empty array.
     *
     * @return array<string,mixed>|null
     */
    private function readJson(): ?array
    {
        $declared = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
        if ($declared > self::MAX_BODY_BYTES) {
            $this->respondTooLarge();
            return null;
        }

        $raw = stream_get_contents(fopen('php://input', 'r') ?: STDIN, self::MAX_BODY_BYTES + 1) ?: '';
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            $this->respondTooLarge();
            return null;
        }
        if ($raw === '') return [];
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private function respondTooLarge(): void
    {
        http_response_code(413);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'payload too large']);
    }

    /** @param array<string,mixed> $result */
    private function respond(array $result): void
    {
        // CORS header is set centrally in public/index.php based on path
        // (only /api/collect + /api/event get it). Do not duplicate here.
        header('Content-Type: application/json');
        if (($result['ok'] ?? false) !== true) {
            $status = (int) ($result['http_status'] ?? 400);
            http_response_code($status);
            unset($result['http_status']);
        }
        echo json_encode($result, JSON_UNESCAPED_SLASHES);
    }
}
