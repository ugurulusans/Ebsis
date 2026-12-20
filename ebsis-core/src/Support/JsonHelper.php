<?php

declare(strict_types=1);

namespace Ebsis\Core\Support;

final class JsonHelper
{
    /**
     * @return array<string, mixed>
     */
    public static function decodeFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException(sprintf('JSON dosyasi okunamadi: %s', $path));
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException(sprintf('JSON dosyasi icerigi alinamadi: %s', $path));
        }

        return self::decodeString($contents, $path);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeString(string $json, string $sourceLabel = 'input'): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(
                sprintf('Gecersiz JSON (%s): %s', $sourceLabel, $e->getMessage()),
                0,
                $e
            );
        }

        if (!is_array($decoded)) {
            throw new \RuntimeException(sprintf('JSON kok ogesi dizi/nesne olmalidir (%s).', $sourceLabel));
        }

        return $decoded;
    }

    /**
     * @param array<mixed> $data
     */
    public static function encode(array $data, bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return json_encode($data, $flags);
    }
}
