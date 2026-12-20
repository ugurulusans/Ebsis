<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Adapter;

if (!interface_exists(\Ebsis\Core\Contracts\UpdateFeedClientInterface::class, false)) {
    return;
}

use Configuration;
use Ebsis\Core\Contracts\UpdateFeedClientInterface;
use Tools;

/**
 * Fetches the EBSİS module update manifest. This is not an ETBİS government API.
 */
final class PrestaShopUpdateFeedClient implements UpdateFeedClientInterface
{
    private const REQUIRED_FIELDS = [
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

    public function fetchManifest(string $channel = 'stable'): array
    {
        $base = (string) Configuration::get('EBSIS_UPDATE_FEED_URL');
        if ($base === '') {
            $base = 'https://releases.ebsis.org/prestashop/manifest.json';
        }

        $this->assertSafeHttpsUrl($base, 'feed URL');

        $url = $base;
        if (!str_contains($url, 'channel=')) {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'channel=' . rawurlencode($channel);
        }

        $raw = Tools::file_get_contents($url);
        if (!is_string($raw) || $raw === '') {
            throw new \RuntimeException('Update manifest could not be downloaded.');
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Update manifest is not valid JSON.');
        }

        $entry = $this->selectPrestaShopEntry($decoded, $channel);
        $this->assertManifestEntry($entry);

        return $entry;
    }

    /**
     * @param array<string, mixed> $decoded
     * @return array<string, mixed>
     */
    private function selectPrestaShopEntry(array $decoded, string $channel): array
    {
        if (isset($decoded['packages']) && is_array($decoded['packages'])) {
            foreach ($decoded['packages'] as $package) {
                if (!is_array($package)) {
                    continue;
                }
                $platform = (string) ($package['platform'] ?? '');
                $name = (string) ($package['package'] ?? '');
                $packageChannel = (string) ($package['channel'] ?? 'stable');
                if (
                    ($platform === 'prestashop' || $name === 'ebsis/prestashop-compliance')
                    && ($packageChannel === $channel || $channel === '')
                ) {
                    return $package;
                }
            }

            throw new \RuntimeException('Manifest packages[] has no prestashop entry.');
        }

        if (isset($decoded['channels']) && is_array($decoded['channels'])) {
            $decoded = $decoded['channels'][$channel] ?? $decoded['channels']['stable'] ?? $decoded;
        }

        if (isset($decoded[0]) && is_array($decoded[0])) {
            foreach ($decoded as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (
                    (($item['platform'] ?? '') === 'prestashop' || ($item['package'] ?? '') === 'ebsis/prestashop-compliance')
                    && (($item['channel'] ?? 'stable') === $channel)
                ) {
                    return $item;
                }
            }
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function assertManifestEntry(array $entry): void
    {
        foreach (self::REQUIRED_FIELDS as $field) {
            if (!array_key_exists($field, $entry)) {
                throw new \RuntimeException('Update manifest is missing field: ' . $field);
            }
        }

        $platform = (string) ($entry['platform'] ?? '');
        $package = (string) ($entry['package'] ?? '');
        if ($platform !== 'prestashop' && $package !== 'ebsis/prestashop-compliance') {
            throw new \RuntimeException('Update manifest platform is not prestashop.');
        }

        if (preg_match('/^[a-f0-9]{64}$/i', (string) $entry['sha256']) !== 1) {
            throw new \RuntimeException('Update manifest sha256 must be a 64-character hex digest.');
        }

        $this->assertSafeHttpsUrl((string) $entry['download_url'], 'download_url');
        $this->assertSafeHttpsUrl((string) $entry['changelog_url'], 'changelog_url');
    }

    private function assertSafeHttpsUrl(string $url, string $label): void
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw new \RuntimeException($label . ' must use the https:// scheme.');
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
            throw new \RuntimeException($label . ' host is not allowed.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $this->assertPublicIp($host, $label);

            return;
        }

        $resolved = gethostbynamel($host);
        if ($resolved === false || $resolved === []) {
            throw new \RuntimeException($label . ' host could not be resolved.');
        }

        foreach ($resolved as $ip) {
            $this->assertPublicIp($ip, $label);
        }
    }

    private function assertPublicIp(string $ip, string $label): void
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new \RuntimeException($label . ' resolves to a private or reserved address.');
        }
    }
}
