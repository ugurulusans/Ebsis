<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Adapter;

use Ebsis\Compliance\Model\Config\Source\Channel;
use Ebsis\Core\Contracts\UpdateFeedClientInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\Client\Curl;
use Psr\Log\LoggerInterface;

/**
 * Fetches and validates the signed EBSIS release manifest JSON via Magento HTTP Curl client.
 * Enforces HTTPS-only URLs, SSRF private/loopback host protection, and 64-hex SHA-256 validation.
 * Never performs self-mutating code overwrites; admins apply updates via Composer + setup:upgrade.
 */
class UpdateFeedClient implements UpdateFeedClientInterface
{
    private const DEFAULT_FEED_URL = 'https://releases.ebsis.org/manifest.json';
    private const TIMEOUT_SECONDS = 10;
    private const PLATFORM_NAME = 'magento2';
    private const PACKAGE_NAME = 'ebsis/magento2-compliance';
    private const REQUIRED_MANIFEST_FIELDS = [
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

    public function __construct(
        private readonly Curl $curl,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchManifest(string $channel = Channel::CHANNEL_STABLE): array
    {
        $feedUrl = trim((string) (
            $this->scopeConfig->getValue(
                'ebsis_compliance/updates/feed_url',
                ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                0
            ) ?: self::DEFAULT_FEED_URL
        ));

        $this->assertSafeHttpsUrl($feedUrl, 'feed_url');

        $separator = str_contains($feedUrl, '?') ? '&' : '?';
        $requestUrl = sprintf(
            '%s%splatform=%s&channel=%s',
            $feedUrl,
            $separator,
            rawurlencode(self::PLATFORM_NAME),
            rawurlencode($channel)
        );

        $this->curl->setOption(CURLOPT_TIMEOUT, self::TIMEOUT_SECONDS);
        $this->curl->setOption(CURLOPT_CONNECTTIMEOUT, 5);
        $this->curl->setOption(CURLOPT_FOLLOWLOCATION, false);
        $this->curl->setOption(CURLOPT_SSL_VERIFYPEER, true);
        $this->curl->setOption(CURLOPT_SSL_VERIFYHOST, 2);
        $this->curl->addHeader('Accept', 'application/json');
        $this->curl->addHeader('User-Agent', 'Ebsis-Magento2-Compliance/0.1.0');

        $this->curl->get($requestUrl);
        $statusCode = $this->curl->getStatus();

        if ($statusCode < 200 || $statusCode >= 300) {
            throw new \RuntimeException(
                sprintf('EBSIS update manifest request failed with HTTP status %d.', $statusCode)
            );
        }

        $body = (string) $this->curl->getBody();
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('EBSIS update manifest response is not valid JSON.');
        }

        $manifest = $this->selectPlatformManifest($decoded, $channel);
        $this->validateManifestFields($manifest);

        return $manifest;
    }

    /**
     * Selects the Magento 2 manifest entry. Multi-platform wrappers (`packages[]`, `releases[]`,
     * or top-level lists) are inspected first before falling back to a single-package payload.
     *
     * @param array<string, mixed> $decoded
     * @return array<string, mixed>
     */
    private function selectPlatformManifest(array $decoded, string $channel): array
    {
        $candidates = [];
        if (isset($decoded['packages']) && is_array($decoded['packages'])) {
            $candidates = $decoded['packages'];
        } elseif (isset($decoded['releases']) && is_array($decoded['releases'])) {
            $candidates = $decoded['releases'];
        } elseif (array_is_list($decoded)) {
            $candidates = $decoded;
        }

        $targetChannel = strtolower(trim($channel));

        if ($candidates !== []) {
            foreach ($candidates as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if ($this->matchesPlatformEntry($entry, $targetChannel)) {
                    return $entry;
                }
            }

            $this->logger->info(
                sprintf(
                    'Ebsis_Compliance: No manifest entry matched platform="%s" (or package="%s") and channel="%s".',
                    self::PLATFORM_NAME,
                    self::PACKAGE_NAME,
                    $channel
                )
            );

            return [];
        }

        if (
            isset($decoded['package'], $decoded['version'])
            && $this->matchesPlatformEntry($decoded, $targetChannel)
        ) {
            return $decoded;
        }

        return [];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function matchesPlatformEntry(array $entry, string $targetChannel): bool
    {
        $platform = strtolower(trim((string) ($entry['platform'] ?? '')));
        $package = strtolower(trim((string) ($entry['package'] ?? '')));
        $entryChannel = strtolower(trim((string) ($entry['channel'] ?? Channel::CHANNEL_STABLE)));

        $platformMatches = ($platform === self::PLATFORM_NAME) || ($package === self::PACKAGE_NAME);
        $channelMatches = ($targetChannel === '') || ($entryChannel === $targetChannel);

        return $platformMatches && $channelMatches;
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function validateManifestFields(array $manifest): void
    {
        if ($manifest === []) {
            return;
        }

        $missing = [];
        foreach (self::REQUIRED_MANIFEST_FIELDS as $field) {
            if (!array_key_exists($field, $manifest)) {
                $missing[] = $field;
            }
        }

        if ($missing !== []) {
            throw new \RuntimeException(
                sprintf(
                    'EBSIS update manifest is missing required fields: %s',
                    implode(', ', $missing)
                )
            );
        }

        $sha256 = trim((string) $manifest['sha256']);
        if (preg_match('/^[a-f0-9]{64}$/i', $sha256) !== 1) {
            throw new \RuntimeException(
                'EBSIS update manifest sha256 field must be a 64-character hexadecimal digest.'
            );
        }

        $this->assertSafeHttpsUrl((string) $manifest['download_url'], 'download_url');
        $this->assertSafeHttpsUrl((string) $manifest['changelog_url'], 'changelog_url');
    }

    /**
     * Enforces HTTPS scheme and blocks SSRF targets (localhost, local/internal domains,
     * userinfo credentials, and private/reserved IPv4 or IPv6 addresses).
     */
    private function assertSafeHttpsUrl(string $url, string $fieldName): void
    {
        $trimmed = trim($url);
        $parts = parse_url($trimmed);

        if (!is_array($parts)) {
            throw new \RuntimeException(sprintf('EBSIS manifest %s is not a valid URL.', $fieldName));
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($scheme !== 'https' || $host === '') {
            throw new \RuntimeException(
                sprintf('EBSIS manifest %s must use HTTPS with a valid host. Refused URL: %s', $fieldName, $trimmed)
            );
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException(
                sprintf('EBSIS manifest %s must not contain embedded credentials.', $fieldName)
            );
        }

        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            throw new \RuntimeException(
                sprintf('EBSIS manifest %s targets a restricted local/internal host: %s', $fieldName, $host)
            );
        }

        // Literal IP address check (IPv4 & IPv6)
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if ($this->isPrivateOrReservedIp($host)) {
                throw new \RuntimeException(
                    sprintf('EBSIS manifest %s targets a private or reserved IP address: %s', $fieldName, $host)
                );
            }
            return;
        }

        // DNS resolution SSRF guard for hostnames (when resolvable)
        $resolvedIps = [];
        $ipv4List = @gethostbynamel($host);
        if (is_array($ipv4List)) {
            $resolvedIps = array_merge($resolvedIps, $ipv4List);
        }

        if (function_exists('dns_get_record')) {
            $aaaaRecords = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaaRecords)) {
                foreach ($aaaaRecords as $record) {
                    if (!empty($record['ipv6'])) {
                        $resolvedIps[] = (string) $record['ipv6'];
                    }
                }
            }
        }

        foreach ($resolvedIps as $ip) {
            if ($this->isPrivateOrReservedIp($ip)) {
                throw new \RuntimeException(
                    sprintf('EBSIS manifest %s host "%s" resolves to a private or reserved IP address.', $fieldName, $host)
                );
            }
        }
    }

    private function isPrivateOrReservedIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false;
    }
}
