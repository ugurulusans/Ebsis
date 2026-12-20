<?php

declare(strict_types=1);

namespace Ebsis\Core\Models;

final class StoreContext
{
    public const ROLE_HS = 'hs';
    public const ROLE_HS_EXPORT = 'hs_export';
    public const ROLE_AHS = 'ahs';
    public const ROLE_INFRASTRUCTURE = 'infrastructure';

    /** @var string[] */
    public const VALID_ROLES = [
        self::ROLE_HS,
        self::ROLE_HS_EXPORT,
        self::ROLE_AHS,
        self::ROLE_INFRASTRUCTURE,
    ];

    /**
     * @param array<string, string> $paymentMappings Platform payment code => ETBIS payment code
     * @param array<string, string> $carrierMappings Platform carrier code => ETBIS carrier code
     * @param string[]              $mobileApps      iOS/Android app identifiers or store URLs
     * @param array<string, mixed>  $metadata        Platform-specific metadata (e.g. website_id, shop_group_id)
     */
    public function __construct(
        public readonly string $storeKey,
        public readonly string $name,
        public readonly string $domain,
        public readonly string $vknTckn,
        public readonly string $mersis = '',
        public readonly string $kep = '',
        public readonly string $role = self::ROLE_HS,
        public readonly string $baseCurrency = 'TRY',
        public readonly array $paymentMappings = [],
        public readonly array $carrierMappings = [],
        public readonly string $infrastructureProvider = '',
        public readonly array $mobileApps = [],
        public readonly bool $active = true,
        public readonly ?string $parentScopeKey = null,
        public readonly array $metadata = [],
    ) {
        if (!in_array($this->role, self::VALID_ROLES, true)) {
            throw new \InvalidArgumentException(
                sprintf('Gecersiz ETBIS rolu "%s". Gecerli roller: %s', $this->role, implode(', ', self::VALID_ROLES))
            );
        }
    }

    public function requiresAnnualCrossBorderReport(): bool
    {
        return $this->role === self::ROLE_HS_EXPORT;
    }

    public function requiresMonthlyCsvReport(): bool
    {
        return $this->role === self::ROLE_AHS || $this->role === self::ROLE_INFRASTRUCTURE;
    }

    public function mapPaymentMethod(string $platformPaymentCode): string
    {
        $normalized = trim($platformPaymentCode);
        if ($normalized === '') {
            return 'OTHER';
        }

        if (isset($this->paymentMappings[$normalized])) {
            return $this->paymentMappings[$normalized];
        }

        $lower = strtolower($normalized);
        foreach ($this->paymentMappings as $key => $mapped) {
            if (strtolower($key) === $lower) {
                return $mapped;
            }
        }

        return strtoupper($normalized);
    }

    public function mapCarrier(string $platformCarrierCode): string
    {
        $normalized = trim($platformCarrierCode);
        if ($normalized === '') {
            return 'OTHER';
        }

        return $this->carrierMappings[$normalized] ?? strtoupper($normalized);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            storeKey: (string) ($data['storeKey'] ?? $data['store_key'] ?? 'default'),
            name: (string) ($data['name'] ?? ''),
            domain: (string) ($data['domain'] ?? ''),
            vknTckn: (string) ($data['vknTckn'] ?? $data['vkn_tckn'] ?? ''),
            mersis: (string) ($data['mersis'] ?? ''),
            kep: (string) ($data['kep'] ?? ''),
            role: (string) ($data['role'] ?? self::ROLE_HS),
            baseCurrency: strtoupper((string) ($data['baseCurrency'] ?? $data['base_currency'] ?? 'TRY')),
            paymentMappings: is_array($data['paymentMappings'] ?? $data['payment_mappings'] ?? null)
                ? (array) ($data['paymentMappings'] ?? $data['payment_mappings'])
                : [],
            carrierMappings: is_array($data['carrierMappings'] ?? $data['carrier_mappings'] ?? null)
                ? (array) ($data['carrierMappings'] ?? $data['carrier_mappings'])
                : [],
            infrastructureProvider: (string) ($data['infrastructureProvider'] ?? $data['infrastructure_provider'] ?? ''),
            mobileApps: is_array($data['mobileApps'] ?? $data['mobile_apps'] ?? null)
                ? array_values((array) ($data['mobileApps'] ?? $data['mobile_apps']))
                : [],
            active: (bool) ($data['active'] ?? true),
            parentScopeKey: isset($data['parentScopeKey']) ? (string) $data['parentScopeKey'] : (isset($data['parent_scope_key']) ? (string) $data['parent_scope_key'] : null),
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'store_key' => $this->storeKey,
            'name' => $this->name,
            'domain' => $this->domain,
            'vkn_tckn' => $this->vknTckn,
            'mersis' => $this->mersis,
            'kep' => $this->kep,
            'role' => $this->role,
            'base_currency' => $this->baseCurrency,
            'payment_mappings' => $this->paymentMappings,
            'carrier_mappings' => $this->carrierMappings,
            'infrastructure_provider' => $this->infrastructureProvider,
            'mobile_apps' => $this->mobileApps,
            'active' => $this->active,
            'parent_scope_key' => $this->parentScopeKey,
            'metadata' => $this->metadata,
        ];
    }
}
