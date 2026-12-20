<?php

declare(strict_types=1);

namespace Ebsis\OpenCart4\Adapters;

use Ebsis\Core\Contracts\UpdateFeedClientInterface;

/**
 * HTTPS-only update manifest client for OpenCart 4.x.
 *
 * Fetches and validates the standard EBSIS update manifest schema.
 * Note: Fetches EBSIS module release metadata ONLY; there is NO ETBIS submission API.
 */
final class OpenCart4UpdateFeedClient implements UpdateFeedClientInterface
{
    public const REQUIRED_FIELDS = [
        'package',
        'platform',
        'version',
        'min_php',
        'min_platform_version',
        'min_core_version',
        'released_at',
        'channel',
        'download_url',
        'sha256',
        'changelog_url',
        'notes',
        'requires_migration',
    ];

    private string $feedUrl;
    private int $timeoutSeconds;

    public function __construct(string $feedUrl, int $timeoutSeconds = 10)
    {
        $this->feedUrl = trim($feedUrl);
        $this->timeoutSeconds = max(3, min(30, $timeoutSeconds));
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchManifest(string $channel = 'stable'): array
    {
        if ($this->feedUrl === '') {
            throw new \RuntimeException('Update feed URL is not configured.');
        }

        $safeChannel = preg_replace('/[^a-z0-9_-]/i', '', $channel) ?: 'stable';
        $url = $this->buildRequestUrl($this->feedUrl, $safeChannel);
        $this->assertSafeHttpsUrl($url);

        $body = $this->httpGet($url);
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Update manifest response is not valid JSON.');
        }

        if (isset($decoded['channels'][$safeChannel]) && is_array($decoded['channels'][$safeChannel])) {
            $manifest = $decoded['channels'][$safeChannel];
        } elseif (isset($decoded['opencart-4x']) && is_array($decoded['opencart-4x'])) {
            $manifest = $decoded['opencart-4x'];
        } else {
            $manifest = $decoded;
        }

        foreach (self::REQUIRED_FIELDS as $field) {
            if (!array_key_exists($field, $manifest)) {
                throw new \RuntimeException(sprintf('Update manifest is missing required field "%s".', $field));
            }
        }

        if (!is_string($manifest['download_url']) || $manifest['download_url'] === '') {
            throw new \RuntimeException('Update manifest download_url is invalid.');
        }
        $this->assertSafeHttpsUrl((string) $manifest['download_url']);

        if (!preg_match('/^[a-f0-9]{64}$/i', (string) $manifest['sha256'])) {
            throw new \RuntimeException('Update manifest sha256 must be a valid 64-character hex digest.');
        }

        return $manifest;
    }

    private function buildRequestUrl(string $baseUrl, string $channel): string
    {
        $separator = str_contains($baseUrl, '?') ? '&' : '?';
        return $baseUrl . $separator . http_build_query([
            'platform' => 'opencart-4x',
            'channel' => $channel,
        ]);
    }

    private function assertSafeHttpsUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new \RuntimeException('Malformed URL.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || $host === '') {
            throw new \RuntimeException('Update feed and package URLs must use HTTPS.');
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true) || str_ends_with($host, '.local')) {
            throw new \RuntimeException('Local/internal hosts are not permitted for update feeds.');
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new \RuntimeException('Private or reserved IP ranges are not permitted for update feeds.');
        }
    }

    private function httpGet(string $url): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new \RuntimeException('Failed to initialize cURL for update feed request.');
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => $this->timeoutSeconds,
                CURLOPT_CONNECTTIMEOUT => min(5, $this->timeoutSeconds),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'User-Agent: EBSIS-OpenCart4-Updater/0.1.0',
                ],
            ]);

            $response = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($response === false || $error !== '') {
                throw new \RuntimeException('Update feed request failed: ' . $error);
            }
            if ($httpCode < 200 || $httpCode >= 300) {
                throw new \RuntimeException(sprintf('Update feed returned HTTP %d.', $httpCode));
            }

            return (string) $response;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $this->timeoutSeconds,
                'follow_location' => 0,
                'header' => "Accept: application/json\r\nUser-Agent: EBSIS-OpenCart4-Updater/0.1.0\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $response = @file_get_contents($url, false, $context);
        if ($response === false) {
            throw new \RuntimeException('Failed to fetch update feed manifest.');
        }

        return $response;
    }
}
