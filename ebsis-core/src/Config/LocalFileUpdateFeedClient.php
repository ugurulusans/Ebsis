<?php

declare(strict_types=1);

namespace Ebsis\Core\Config;

use Ebsis\Core\Contracts\UpdateFeedClientInterface;
use Ebsis\Core\Support\JsonHelper;

/**
 * Yerel dosya sistemindeki manifest.json dosyasini okuyan guncelleme besleme istemcisi.
 */
final class LocalFileUpdateFeedClient implements UpdateFeedClientInterface
{
    public function __construct(private readonly string $manifestPath)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchManifest(string $channel = 'stable'): array
    {
        $manifest = JsonHelper::decodeFile($this->manifestPath);
        $manifestChannel = (string) ($manifest['channel'] ?? 'stable');

        if ($channel !== '' && $manifestChannel !== $channel && isset($manifest['packages']) && is_array($manifest['packages'])) {
            $filtered = array_values(array_filter(
                $manifest['packages'],
                static fn (mixed $pkg): bool => is_array($pkg) && (($pkg['channel'] ?? 'stable') === $channel)
            ));
            $manifest['packages'] = $filtered;
        }

        return $manifest;
    }
}
