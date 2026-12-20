<?php

declare(strict_types=1);

namespace Ebsis\Core\Schema;

use Ebsis\Core\Support\JsonHelper;

final class CodeListLoader
{
    private string $codesDirectory;

    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    public function __construct(?string $codesDirectory = null)
    {
        $this->codesDirectory = $codesDirectory ?? dirname(__DIR__, 2) . '/schemas/codes';
    }

    /**
     * @return array<string, mixed>
     */
    public function load(string $name): array
    {
        if (isset($this->cache[$name])) {
            return $this->cache[$name];
        }

        $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '', $name) ?? '';
        $path = rtrim($this->codesDirectory, '/\\') . DIRECTORY_SEPARATOR . $safeName . '.json';
        $data = JsonHelper::decodeFile($path);
        $this->cache[$name] = $data;

        return $data;
    }

    /**
     * @return array<string, string> code => name
     */
    public function getProvinceMap(): array
    {
        $data = $this->load('tr_provinces');
        $map = [];
        foreach ((array) ($data['items'] ?? []) as $item) {
            if (is_array($item) && isset($item['code'], $item['name'])) {
                $map[(string) $item['code']] = (string) $item['name'];
            }
        }

        return $map;
    }

    public function isValidProvinceCode(string $code): bool
    {
        $padded = str_pad(trim($code), 2, '0', STR_PAD_LEFT);
        $map = $this->getProvinceMap();

        return isset($map[$padded]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getCountryMap(): array
    {
        $data = $this->load('countries');
        $map = [];
        foreach ((array) ($data['items'] ?? []) as $item) {
            if (is_array($item) && isset($item['code'])) {
                $map[strtoupper((string) $item['code'])] = $item;
            }
        }

        return $map;
    }

    public function isValidCountryCode(string $code): bool
    {
        $upper = strtoupper(trim($code));
        if (preg_match('/^[A-Z]{2}$/', $upper) !== 1) {
            return false;
        }

        $map = $this->getCountryMap();
        if (isset($map[$upper])) {
            return true;
        }

        // ISO 3166-1 alpha-2 iki harfli kodlara genel format gecisi, listede yoksa da uyariyla kabul edilebilir
        return true;
    }

    public function isKnownCountryCode(string $code): bool
    {
        $upper = strtoupper(trim($code));
        $map = $this->getCountryMap();

        return isset($map[$upper]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getDeadlinesConfig(): array
    {
        return $this->load('deadlines');
    }

    /**
     * @return array<string, mixed>
     */
    public function getRolesConfig(): array
    {
        return $this->load('roles');
    }

    /**
     * @return array<string, mixed>
     */
    public function getPaymentMethodsConfig(): array
    {
        return $this->load('payment_methods');
    }

    /**
     * Bilinen odeme yontemi kodlarini ve alias'larini buyuk harf map olarak dondurur.
     *
     * @return array<string, string> normalizedCode => canonicalCode
     */
    public function getPaymentMethodCodeMap(): array
    {
        $data = $this->getPaymentMethodsConfig();
        $map = [];
        foreach ((array) ($data['items'] ?? []) as $item) {
            if (!is_array($item) || !isset($item['code'])) {
                continue;
            }
            $canonical = strtoupper(trim((string) $item['code']));
            if ($canonical === '') {
                continue;
            }
            $map[$canonical] = $canonical;
            foreach ((array) ($item['aliases'] ?? []) as $alias) {
                $normAlias = strtoupper(trim((string) $alias));
                if ($normAlias !== '') {
                    $map[$normAlias] = $canonical;
                }
            }
        }

        return $map;
    }

    public function isKnownPaymentMethodCode(string $code): bool
    {
        $normalized = strtoupper(trim($code));
        if ($normalized === '') {
            return false;
        }

        $map = $this->getPaymentMethodCodeMap();

        return isset($map[$normalized]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getCarriersConfig(): array
    {
        return $this->load('carriers');
    }
}
