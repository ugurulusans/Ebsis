<?php

declare(strict_types=1);

namespace Ebsis\Core\Models;

final class ConfigSnapshot
{
    /**
     * @param string[]             $paymentProviders
     * @param string[]             $carriers
     * @param string[]             $mobileApps
     * @param array<string, mixed> $extra
     */
    public function __construct(
        public readonly string $storeKey,
        public readonly \DateTimeImmutable $capturedAt,
        public readonly string $domain,
        public readonly string $vknTckn,
        public readonly string $mersis,
        public readonly string $kep,
        public readonly string $role,
        public readonly array $paymentProviders = [],
        public readonly array $carriers = [],
        public readonly string $infrastructureProvider = '',
        public readonly array $mobileApps = [],
        public readonly array $extra = [],
        public readonly ?string $databaseCountry = null,
    ) {
    }

    public function getDatabaseCountry(): ?string
    {
        return $this->databaseCountry;
    }

    public static function fromStoreContext(StoreContext $store, ?\DateTimeImmutable $capturedAt = null): self
    {
        $payments = array_values(array_unique(array_filter(array_map('trim', array_values($store->paymentMappings)))));
        sort($payments);

        $carriers = array_values(array_unique(array_filter(array_map('trim', array_values($store->carrierMappings)))));
        sort($carriers);

        $apps = array_values(array_unique(array_filter(array_map('trim', $store->mobileApps))));
        sort($apps);

        $rawDbCountry = $store->metadata['database_country'] ?? $store->metadata['databaseCountry'] ?? null;
        $dbCountry = is_string($rawDbCountry) && trim($rawDbCountry) !== ''
            ? strtoupper(trim($rawDbCountry))
            : null;

        return new self(
            storeKey: $store->storeKey,
            capturedAt: $capturedAt ?? new \DateTimeImmutable('now'),
            domain: strtolower(trim($store->domain)),
            vknTckn: trim($store->vknTckn),
            mersis: trim($store->mersis),
            kep: strtolower(trim($store->kep)),
            role: $store->role,
            paymentProviders: $payments,
            carriers: $carriers,
            infrastructureProvider: trim($store->infrastructureProvider),
            mobileApps: $apps,
            extra: $store->metadata,
            databaseCountry: $dbCountry,
        );
    }

    public function getFingerprint(): string
    {
        $payload = $this->toArray();
        unset($payload['captured_at']);

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $capturedRaw = $data['capturedAt'] ?? $data['captured_at'] ?? 'now';
        $capturedAt = $capturedRaw instanceof \DateTimeImmutable
            ? $capturedRaw
            : new \DateTimeImmutable((string) $capturedRaw);

        $extra = is_array($data['extra'] ?? null) ? $data['extra'] : [];
        $rawDbCountry = $data['databaseCountry']
            ?? $data['database_country']
            ?? $extra['database_country']
            ?? $extra['databaseCountry']
            ?? null;
        $dbCountry = is_string($rawDbCountry) && trim($rawDbCountry) !== ''
            ? strtoupper(trim($rawDbCountry))
            : null;

        return new self(
            storeKey: (string) ($data['storeKey'] ?? $data['store_key'] ?? 'default'),
            capturedAt: $capturedAt,
            domain: (string) ($data['domain'] ?? ''),
            vknTckn: (string) ($data['vknTckn'] ?? $data['vkn_tckn'] ?? ''),
            mersis: (string) ($data['mersis'] ?? ''),
            kep: (string) ($data['kep'] ?? ''),
            role: (string) ($data['role'] ?? StoreContext::ROLE_HS),
            paymentProviders: array_values((array) ($data['paymentProviders'] ?? $data['payment_providers'] ?? [])),
            carriers: array_values((array) ($data['carriers'] ?? [])),
            infrastructureProvider: (string) ($data['infrastructureProvider'] ?? $data['infrastructure_provider'] ?? ''),
            mobileApps: array_values((array) ($data['mobileApps'] ?? $data['mobile_apps'] ?? [])),
            extra: $extra,
            databaseCountry: $dbCountry,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'store_key' => $this->storeKey,
            'captured_at' => $this->capturedAt->format(\DateTimeInterface::ATOM),
            'domain' => $this->domain,
            'vkn_tckn' => $this->vknTckn,
            'mersis' => $this->mersis,
            'kep' => $this->kep,
            'role' => $this->role,
            'payment_providers' => $this->paymentProviders,
            'carriers' => $this->carriers,
            'infrastructure_provider' => $this->infrastructureProvider,
            'mobile_apps' => $this->mobileApps,
            'extra' => $this->extra,
            'database_country' => $this->databaseCountry,
        ];
    }
}
