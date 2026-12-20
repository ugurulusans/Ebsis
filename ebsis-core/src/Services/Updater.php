<?php

declare(strict_types=1);

namespace Ebsis\Core\Services;

use Ebsis\Core\Contracts\UpdateFeedClientInterface;
use Ebsis\Core\Support\SemVer;
use Ebsis\Core\Updater\MigrationRunner;

/**
 * Uzak/yerel manifest.json tabanli guncelleme denetleyici, SHA-256 dogrulayici
 * ve migration tetikleyici.
 */
final class Updater
{
    /** @var string[] */
    public const REQUIRED_MANIFEST_FIELDS = [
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
        private readonly UpdateFeedClientInterface $feedClient,
        private readonly ?MigrationRunner $migrationRunner = null,
    ) {
    }

    /**
     * @return array{
     *   update_available: bool,
     *   compatible: bool,
     *   incompatibility_reasons: string[],
     *   current_version: string,
     *   latest_version: string,
     *   requires_migration: bool,
     *   manifest_entry: array<string, mixed>
     * }
     */
    public function checkForUpdate(
        string $currentVersion,
        string $platform = 'core',
        string $channel = 'stable',
        ?string $currentPhpVersion = null,
        ?string $currentPlatformVersion = null,
        ?string $currentCoreVersion = null,
    ): array {
        $manifest = $this->feedClient->fetchManifest($channel);
        $entry = $this->resolvePlatformEntry($manifest, $platform, $channel);

        $this->assertManifestEntryValid($entry);

        $latestVersion = (string) $entry['version'];
        $updateAvailable = SemVer::isGreaterThan($latestVersion, $currentVersion);

        $reasons = [];
        $phpVersion = $currentPhpVersion ?? PHP_VERSION;
        if (!SemVer::satisfiesMin($phpVersion, (string) $entry['min_php'])) {
            $reasons[] = sprintf(
                'PHP surumu yetersiz: mevcut %s, gereken >= %s.',
                $phpVersion,
                (string) $entry['min_php']
            );
        }

        if (
            $currentPlatformVersion !== null
            && (string) $entry['min_platform_version'] !== ''
            && (string) $entry['min_platform_version'] !== '0.0.0'
            && !SemVer::satisfiesMin($currentPlatformVersion, (string) $entry['min_platform_version'])
        ) {
            $reasons[] = sprintf(
                'Platform surumu yetersiz: mevcut %s, gereken >= %s.',
                $currentPlatformVersion,
                (string) $entry['min_platform_version']
            );
        }

        if (
            $currentCoreVersion !== null
            && (string) $entry['min_core_version'] !== ''
            && !SemVer::satisfiesMin($currentCoreVersion, (string) $entry['min_core_version'])
        ) {
            $reasons[] = sprintf(
                'ebsis-core surumu yetersiz: mevcut %s, gereken >= %s.',
                $currentCoreVersion,
                (string) $entry['min_core_version']
            );
        }

        return [
            'update_available' => $updateAvailable,
            'compatible' => $reasons === [],
            'incompatibility_reasons' => $reasons,
            'current_version' => $currentVersion,
            'latest_version' => $latestVersion,
            'requires_migration' => (bool) $entry['requires_migration'],
            'manifest_entry' => $entry,
        ];
    }

    public function verifyArtifactChecksum(string $filePath, string $expectedSha256): bool
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return false;
        }

        $actual = hash_file('sha256', $filePath);
        if ($actual === false) {
            return false;
        }

        return hash_equals(strtolower(trim($expectedSha256)), strtolower($actual));
    }

    public function verifyContentChecksum(string $content, string $expectedSha256): bool
    {
        $actual = hash('sha256', $content);

        return hash_equals(strtolower(trim($expectedSha256)), strtolower($actual));
    }

    /**
     * @return string[]
     */
    public function runPendingMigrations(?string $targetVersion = null): array
    {
        if ($this->migrationRunner === null) {
            return [];
        }

        return $this->migrationRunner->migrate($targetVersion);
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    private function resolvePlatformEntry(array $manifest, string $platform, string $channel): array
    {
        if (($manifest['platform'] ?? null) === $platform) {
            $entryChannel = (string) ($manifest['channel'] ?? 'stable');
            if ($channel !== '' && $entryChannel !== $channel) {
                throw new \RuntimeException(
                    sprintf(
                        'Tekil manifest kanali uyusmuyor: istenen "%s", manifest kanali "%s" (platform: "%s").',
                        $channel,
                        $entryChannel,
                        $platform
                    )
                );
            }

            return $manifest;
        }

        if (isset($manifest['packages']) && is_array($manifest['packages'])) {
            foreach ($manifest['packages'] as $pkg) {
                if (
                    is_array($pkg)
                    && ($pkg['platform'] ?? null) === $platform
                    && ($channel === '' || (string) ($pkg['channel'] ?? 'stable') === $channel)
                ) {
                    return $pkg;
                }
            }
        }

        throw new \RuntimeException(
            sprintf('Manifest icinde "%s" platformu (%s kanali) icin paket kaydi bulunamadi.', $platform, $channel)
        );
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function assertManifestEntryValid(array $entry): void
    {
        foreach (self::REQUIRED_MANIFEST_FIELDS as $field) {
            if (!array_key_exists($field, $entry)) {
                throw new \RuntimeException(sprintf('Manifest eksik zorunlu alan iceriyor: "%s".', $field));
            }
        }

        if (!SemVer::isValid((string) $entry['version'])) {
            throw new \RuntimeException(sprintf('Gecersiz SemVer surumu: "%s".', (string) $entry['version']));
        }

        if (preg_match('/^[a-f0-9]{64}$/i', (string) $entry['sha256']) !== 1) {
            throw new \RuntimeException('Manifest sha256 alani 64 karakterlik hex degeri olmalidir.');
        }

        $downloadUrl = trim((string) $entry['download_url']);
        if (!$this->isValidHttpsUrl($downloadUrl)) {
            throw new \RuntimeException(
                sprintf('Manifest download_url yalnizca gecerli https:// semasini kullanabilir: "%s".', $downloadUrl)
            );
        }

        $changelogUrl = trim((string) $entry['changelog_url']);
        if ($changelogUrl !== '' && !$this->isValidHttpsUrl($changelogUrl)) {
            throw new \RuntimeException(
                sprintf('Manifest changelog_url doluysa yalnizca gecerli https:// semasini kullanabilir: "%s".', $changelogUrl)
            );
        }
    }

    private function isValidHttpsUrl(string $url): bool
    {
        if ($url === '' || !str_starts_with(strtolower($url), 'https://')) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        return $scheme === 'https' && $host !== '';
    }
}
