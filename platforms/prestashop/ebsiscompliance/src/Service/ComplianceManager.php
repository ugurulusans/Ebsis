<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Service;

if (!interface_exists(\Ebsis\Core\Contracts\StoreRepositoryInterface::class, false)) {
    return;
}

use Carrier;
use CMS;
use Configuration;
use Context;
use DateTimeImmutable;
use Db;
use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Contracts\ExchangeRateProviderInterface;
use Ebsis\Core\Contracts\OrderProviderInterface;
use Ebsis\Core\Contracts\StoreRepositoryInterface;
use Ebsis\Core\Contracts\UpdateFeedClientInterface;
use Ebsis\Core\Contracts\VendorProviderInterface;
use Ebsis\Core\Models\ChangeEvent;
use Ebsis\Core\Models\ConfigSnapshot;
use Ebsis\Core\Models\StoreContext;
use Ebsis\Core\Schema\TemplateDefinition;
use Ebsis\Core\Services\ChangeDetector;
use Ebsis\Core\Services\ComplianceCalendar;
use Ebsis\Core\Services\CrossBorderReportBuilder;
use Ebsis\Core\Services\CsvExporter;
use Ebsis\Core\Services\CsvValidator;
use Ebsis\Core\Services\LegacyQrScanner;
use Ebsis\Core\Services\TemplateRegistry;
use Ebsis\Core\Services\Updater;
use Ebsis\PrestaShop\Support\ShopIdentity;
use Ebsis\PrestaShop\Support\ShopKey;
use Module;
use Shop;

/**
 * Orchestrates single-shop and consolidated reporting, change detection,
 * legacy QR scanning and update checks for PrestaShop 8.x/9.x.
 */
final class ComplianceManager
{
    public const ROLES = ['hs', 'hs_export', 'ahs', 'infrastructure'];

    public function __construct(
        private readonly StoreRepositoryInterface $stores,
        private readonly OrderProviderInterface $orders,
        private readonly ConfigStorageInterface $config,
        private readonly ExchangeRateProviderInterface $rates,
        private readonly VendorProviderInterface $vendors,
        private readonly UpdateFeedClientInterface $updates,
    ) {
    }

    public static function createDefault(): self
    {
        return new self(
            new \Ebsis\PrestaShop\Adapter\ShopStoreRepository(),
            new \Ebsis\PrestaShop\Adapter\PrestaShopOrderProvider(),
            new \Ebsis\PrestaShop\Adapter\PrestaShopConfigStorage(),
            new \Ebsis\PrestaShop\Adapter\PrestaShopExchangeRateProvider(),
            new \Ebsis\PrestaShop\Adapter\PrestaShopVendorProvider(),
            new \Ebsis\PrestaShop\Adapter\PrestaShopUpdateFeedClient(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboard(): array
    {
        $storeKeys = $this->contextStoreKeys();
        foreach ($storeKeys as $storeKey) {
            ShopIdentity::prefillDatabaseCountry(ShopKey::toShopId($storeKey));
        }

        $alerts = [];
        foreach ($storeKeys as $storeKey) {
            $alerts = array_merge($alerts, $this->pendingChangeAlerts($storeKey));
        }

        $vendorWarnings = $this->collectVendorWarnings($storeKeys);
        $identities = [];
        foreach ($storeKeys as $storeKey) {
            $identities[] = array_merge(
                ['store_key' => $storeKey],
                ShopIdentity::forShop(ShopKey::toShopId($storeKey))
            );
        }

        return [
            'context' => ShopKey::contextLabel(),
            'multistore' => Shop::isFeatureActive(),
            'stores' => $this->stores->getActiveStores(),
            'store_keys' => $storeKeys,
            'role' => $this->currentRole(),
            'alerts' => $alerts,
            'calendar' => $this->calendarItems(),
            'core_available' => true,
            'qr_program_deprecated' => true,
            'etbis_public_api' => false,
            'vkn_groups' => $this->vknGroups($storeKeys),
            'checklist' => $this->setupChecklist($storeKeys, $alerts, $vendorWarnings),
            'identities' => $identities,
            'vendor_warnings' => $vendorWarnings,
            'template_imported' => $this->hasCustomTemplate($this->currentRole(), $storeKeys[0] ?? null),
        ];
    }

    /**
     * @return array{
     *   rows: list<array<string, mixed>>,
     *   csv: string,
     *   role: string,
     *   consolidated: bool,
     *   store_keys: list<string>,
     *   files: list<array<string, mixed>>,
     *   download: string
     * }
     */
    public function buildReport(
        string $role,
        ?string $storeKey,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        bool $consolidated,
        ?string $vknGroup = null
    ): array {
        $role = $this->normalizeRole($role);
        $keys = $this->resolveExportKeys($storeKey, $vknGroup);
        $groups = $this->groupKeysByVkn($keys);
        $files = [];

        foreach ($groups as $vkn => $groupKeys) {
            $vkn = (string) $vkn;
            $groupKeys = array_map('strval', $groupKeys);
            if ($consolidated || count($groupKeys) === 1) {
                $rows = $this->buildRowsForKeys($role, $groupKeys, $from, $to, $consolidated && count($groupKeys) > 1);
                $csv = $this->exportCsv($role, $rows, $groupKeys[0] ?? null);
                $files[] = [
                    'vkn' => $vkn,
                    'store_keys' => $groupKeys,
                    'filename' => $this->csvFilename($role, (string) $vkn, $groupKeys),
                    'csv' => $csv,
                    'rows' => $rows,
                ];
                continue;
            }

            foreach ($groupKeys as $oneKey) {
                $oneKey = (string) $oneKey;
                $rows = $this->buildRowsForKeys($role, [$oneKey], $from, $to, false);
                $csv = $this->exportCsv($role, $rows, $oneKey);
                $files[] = [
                    'vkn' => $vkn,
                    'store_keys' => [$oneKey],
                    'filename' => $this->csvFilename($role, (string) $vkn, [$oneKey]),
                    'csv' => $csv,
                    'rows' => $rows,
                ];
            }
        }

        if ($files === []) {
            throw new \RuntimeException('No store or VKN group is available for CSV export.');
        }

        $first = $files[0];

        return [
            'rows' => $first['rows'],
            'csv' => $first['csv'],
            'role' => $role,
            'consolidated' => $consolidated,
            'store_keys' => $keys,
            'files' => $files,
            'download' => count($files) > 1 ? 'zip' : 'csv',
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function exportCsv(string $role, array $rows, ?string $storeKey = null): string
    {
        $role = $this->normalizeRole($role);
        $exporter = new CsvExporter();
        $template = $this->templateForRole($role, $storeKey);

        if ($template instanceof TemplateDefinition) {
            return $exporter->export($template, $rows);
        }

        $headers = $this->headersForRole($role);
        $rawRows = [];
        foreach ($rows as $row) {
            $line = [];
            foreach ($this->columnKeysForRole($role) as $key) {
                $line[] = $row[$key] ?? '';
            }
            $rawRows[] = $line;
        }

        return $exporter->exportRaw($headers, $rawRows);
    }

    /**
     * @return array{valid: bool, errors: list<string>, warnings: list<string>}
     */
    public function validateCsv(string $csv, string $role, ?string $storeKey = null): array
    {
        $role = $this->normalizeRole($role);
        $template = $this->templateForRole($role, $storeKey);

        if (!$template instanceof TemplateDefinition) {
            return $this->validateHsCsv($csv);
        }

        $result = (new CsvValidator())->validate($csv, $template);

        return [
            'valid' => (bool) $result['valid'],
            'errors' => $this->stringifyIssues($result['errors'] ?? []),
            'warnings' => $this->stringifyIssues($result['warnings'] ?? []),
        ];
    }

    public function importCustomTemplate(string $role, string $sampleCsv, ?string $storeKey = null): TemplateDefinition
    {
        $role = $this->normalizeRole($role);
        $templateId = $this->templateIdForRole($role);
        if ($templateId === null) {
            throw new \InvalidArgumentException('This role has no e-Devlet CSV template to import.');
        }

        $scope = ($storeKey !== null && $storeKey !== '') ? $storeKey : ShopKey::GLOBAL_SCOPE;

        return $this->templateRegistry()->importCustomCsvHeader($templateId, $sampleCsv, $scope);
    }

    /**
     * @return list<ChangeEvent>
     */
    public function detectChanges(?string $storeKey = null): array
    {
        $keys = $storeKey ? [$storeKey] : $this->contextStoreKeys();
        $detector = new ChangeDetector($this->config);
        $events = [];

        foreach ($keys as $key) {
            if (ShopKey::isGlobal($key)) {
                continue;
            }
            $previous = $this->config->getLatestSnapshot($key);
            $current = $this->captureSnapshot($key);
            $detected = $detector->detectChanges($previous, $current);
            $this->config->saveSnapshot($current);

            foreach ($detected as $event) {
                $this->persistChangeEvent($key, $event);
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function scanLegacyQr(?string $storeKey = null): array
    {
        $keys = $storeKey ? [$storeKey] : $this->contextStoreKeys();
        $scanner = new LegacyQrScanner();
        $findings = [];

        foreach ($keys as $key) {
            if (ShopKey::isGlobal($key)) {
                continue;
            }
            $documents = $this->collectScanDocuments($key);
            $filePaths = [];
            foreach ($documents as $document) {
                if (($document['path'] ?? '') !== '') {
                    $filePaths[] = $document['path'];
                    continue;
                }
                foreach ($scanner->scanHtml($document['content'], $key . ':' . $document['location']) as $finding) {
                    $findings[] = $finding->toArray();
                }
            }
            foreach ($scanner->scanFiles($filePaths) as $finding) {
                $findings[] = $finding->toArray();
            }
        }

        return $findings;
    }

    /**
     * @return array<string, mixed>
     */
    public function checkUpdates(string $channel = 'stable'): array
    {
        $module = Module::getInstanceByName('ebsiscompliance');
        $current = (string) ($module->version ?? '0.1.0');
        $coreVersion = defined('EBSIS_CORE_VERSION') ? (string) EBSIS_CORE_VERSION : '0.1.0';
        $updater = new Updater($this->updates);

        return $updater->checkForUpdate(
            $current,
            'prestashop',
            $channel,
            PHP_VERSION,
            defined('_PS_VERSION_') ? (string) _PS_VERSION_ : null,
            $coreVersion,
        );
    }

    public function captureSnapshot(string $storeKey): ConfigSnapshot
    {
        if (ShopKey::isGlobal($storeKey)) {
            throw new \InvalidArgumentException('Global scope does not capture a shop snapshot.');
        }

        $shopId = ShopKey::toShopId($storeKey);
        $scope = ShopKey::scopeFromShopId($shopId);
        $idLang = (int) Configuration::get('PS_LANG_DEFAULT');
        ShopIdentity::prefillDatabaseCountry($shopId);
        $identity = ShopIdentity::forShop($shopId);
        $databaseCountry = (string) Configuration::get(
            'EBSIS_DATABASE_COUNTRY',
            null,
            $scope['id_shop_group'],
            $scope['id_shop']
        );
        if ($databaseCountry === '') {
            $databaseCountry = $identity['database_country'];
        }

        $payments = [];
        $carriers = [];
        $this->withinShop($shopId, function () use ($idLang, $shopId, &$payments, &$carriers): void {
            foreach (\PaymentModule::getInstalledPaymentModules() as $module) {
                $name = (string) ($module['name'] ?? '');
                $idModule = (int) ($module['id_module'] ?? 0);
                if ($name === '') {
                    continue;
                }
                if ($idModule > 0 && !$this->moduleEnabledOnShop($idModule, $shopId)) {
                    continue;
                }
                $payments[] = $name;
            }

            foreach (Carrier::getCarriers($idLang, true, false, false, null, Carrier::ALL_CARRIERS) as $carrier) {
                $idCarrier = (int) ($carrier['id_carrier'] ?? 0);
                if ($idCarrier > 0 && !$this->carrierEnabledOnShop($idCarrier, $shopId)) {
                    continue;
                }
                $carriers[] = (string) ($carrier['name'] ?? $carrier['id_carrier'] ?? '');
            }
        });

        $payments = array_values(array_unique(array_filter($payments)));
        $carriers = array_values(array_unique(array_filter($carriers)));
        sort($payments);
        sort($carriers);

        $mobileApps = $this->config->get($storeKey, 'mobile_apps', []);
        if (!is_array($mobileApps)) {
            $mobileApps = [];
        }

        $domain = strtolower(trim((string) Configuration::get('PS_SHOP_DOMAIN', null, $scope['id_shop_group'], $scope['id_shop'])));
        if ($domain === '') {
            $domain = strtolower(trim($identity['domain']));
        }

        return new ConfigSnapshot(
            storeKey: $storeKey,
            capturedAt: new DateTimeImmutable('now'),
            domain: $domain,
            vknTckn: (string) $this->config->get($storeKey, 'vkn_tckn', ''),
            mersis: (string) $this->config->get($storeKey, 'mersis', ''),
            kep: (string) $this->config->get($storeKey, 'kep', ''),
            role: $this->normalizeRole((string) $this->config->get($storeKey, 'role', 'hs')),
            paymentProviders: $payments,
            carriers: $carriers,
            infrastructureProvider: (string) $this->config->get($storeKey, 'infrastructure_provider', ''),
            mobileApps: array_values($mobileApps),
            extra: [
                'id_shop' => $scope['id_shop'],
                'id_shop_group' => $scope['id_shop_group'],
                'database_country' => strtoupper($databaseCountry),
                'shop_name' => $identity['shop_name'],
                'shop_email' => $identity['shop_email'],
                'shop_details' => $identity['shop_details'],
                'shop_phone' => $identity['shop_phone'],
                'shop_address' => $identity['shop_address'],
                'ssl_domain' => $identity['ssl_domain'],
            ],
            databaseCountry: $databaseCountry !== '' ? strtoupper($databaseCountry) : null,
        );
    }

    /**
     * @return list<string>
     */
    public function contextStoreKeys(): array
    {
        $keys = [];
        foreach (ShopKey::shopIdsInContext() as $shopId) {
            $keys[] = ShopKey::fromShopId($shopId);
        }

        return $keys;
    }

    public function currentRole(): string
    {
        $keys = $this->contextStoreKeys();
        $key = $keys[0] ?? ShopKey::fromShopId((int) Context::getContext()->shop->id);

        return $this->normalizeRole((string) $this->config->get($key, 'role', Configuration::get('EBSIS_ROLE') ?: 'hs'));
    }

    /**
     * @param list<string> $storeKeys
     * @return list<array<string, mixed>>
     */
    public function vknGroups(array $storeKeys): array
    {
        $groups = [];
        foreach ($this->groupKeysByVkn($storeKeys) as $vkn => $keys) {
            $vkn = (string) $vkn;
            $keys = array_map('strval', $keys);
            $names = [];
            $missing = str_starts_with((string) $vkn, 'UNASSIGNED:');
            foreach ($keys as $key) {
                $key = (string) $key;
                $store = $this->stores->getStore($key);
                $names[] = $store instanceof StoreContext ? $store->name : $key;
            }
            $groups[] = [
                'vkn' => $missing ? '' : (string) $vkn,
                'group_key' => (string) $vkn,
                'missing_vkn' => $missing,
                'store_keys' => $keys,
                'store_names' => $names,
                'store_count' => count($keys),
            ];
        }

        return $groups;
    }

    /**
     * @param list<string> $keys
     * @return list<array<string, mixed>>
     */
    private function buildRowsForKeys(
        string $role,
        array $keys,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        bool $consolidated
    ): array {
        return match ($role) {
            'hs_export' => $this->buildCrossBorderRows($keys, (int) $from->format('Y'), $consolidated),
            'ahs' => $this->buildAhsRows($keys, $from, $to),
            'infrastructure' => $this->buildInfrastructureRows($keys, $from, $to),
            default => $this->buildHsRows($keys, $from, $to),
        };
    }

    /**
     * @param list<string> $storeKeys
     * @return list<array<string, mixed>>
     */
    private function buildCrossBorderRows(array $storeKeys, int $year, bool $consolidated): array
    {
        $stores = $this->loadStores($storeKeys);
        $this->assertSingleVkn($stores);
        $builder = new CrossBorderReportBuilder($this->orders, $this->rates);

        if ($consolidated && count($stores) > 1) {
            $byVkn = $builder->buildConsolidatedByVkn($stores, $year);
            if (count($byVkn) !== 1) {
                throw new \RuntimeException('Different VKN values cannot share one CSV file.');
            }
            $rows = [];
            foreach ($byVkn as $vknKey => $vknRows) {
                $vknKey = (string) $vknKey;
                foreach ($builder->toTemplateRows($vknRows) as $row) {
                    $rows[] = $row;
                }
            }

            return $rows;
        }

        if (count($stores) === 1) {
            return $builder->toTemplateRows($builder->buildForStore($stores[0], $year));
        }

        throw new \RuntimeException('Select one store, or consolidate only stores that share the same VKN.');
    }

    /**
     * @param list<string> $storeKeys
     * @return list<array<string, mixed>>
     */
    private function buildAhsRows(array $storeKeys, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $this->assertSingleVkn($this->loadStores($storeKeys));
        $rows = [];
        foreach ($storeKeys as $storeKey) {
            foreach ($this->vendors->getVendors($storeKey, $from, $to) as $vendor) {
                $rows[] = $vendor->toTemplateRow();
            }
        }

        return $rows;
    }

    /**
     * @param list<string> $storeKeys
     * @return list<array<string, mixed>>
     */
    private function buildInfrastructureRows(array $storeKeys, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $this->assertSingleVkn($this->loadStores($storeKeys));
        $rows = [];
        foreach ($storeKeys as $storeKey) {
            $store = $this->stores->getStore($storeKey);
            $rows[] = [
                'period_year' => (int) $from->format('Y'),
                'period_month' => (int) $from->format('n'),
                'client_vkn_tckn' => (string) $this->config->get($storeKey, 'vkn_tckn', ''),
                'domain' => $store instanceof StoreContext ? (string) $store->domain : '',
                'service_start_date' => $from->format('Y-m-d'),
                'status' => 'aktif',
            ];
        }

        return $rows;
    }

    /**
     * @param list<string> $storeKeys
     * @return list<array<string, mixed>>
     */
    private function buildHsRows(array $storeKeys, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $this->assertSingleVkn($this->loadStores($storeKeys));
        $rows = [];
        foreach ($storeKeys as $storeKey) {
            $count = 0;
            $total = 0.0;
            foreach ($this->orders->getOrders($storeKey, $from, $to) as $order) {
                if ($order->isCancelled()) {
                    continue;
                }
                $count++;
                $total += $this->rates->convertToTry($order->getNetAmount(), $order->currencyCode, $order->orderDate);
            }
            $rows[] = [
                'period_year' => (int) $from->format('Y'),
                'period_month' => (int) $from->format('n'),
                'store_key' => $storeKey,
                'order_count' => $count,
                'net_amount_try' => round($total, 2),
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function resolveExportKeys(?string $storeKey, ?string $vknGroup): array
    {
        $keys = $this->contextStoreKeys();
        if ($storeKey !== null && $storeKey !== '') {
            if (!in_array($storeKey, $keys, true)) {
                throw new \InvalidArgumentException('Selected store is outside the current multistore context.');
            }
            $keys = [$storeKey];
        }

        if ($vknGroup !== null && $vknGroup !== '') {
            $filtered = [];
            foreach ($keys as $key) {
                if ($this->vknKeyForStore($key) === $vknGroup) {
                    $filtered[] = $key;
                }
            }
            if ($filtered === []) {
                throw new \InvalidArgumentException('Selected VKN group has no store in the current context.');
            }
            $keys = $filtered;
        }

        return $keys;
    }

    /**
     * @param list<string> $keys
     * @return array<string, list<string>>
     */
    private function groupKeysByVkn(array $keys): array
    {
        $groups = [];
        foreach ($keys as $key) {
            $key = (string) $key;
            $vkn = (string) $this->vknKeyForStore($key);
            $groups[$vkn][] = $key;
        }
        ksort($groups);

        $normalized = [];
        foreach ($groups as $vkn => $groupKeys) {
            $normalized[(string) $vkn] = array_map('strval', $groupKeys);
        }

        return $normalized;
    }

    private function vknKeyForStore(string $storeKey): string
    {
        $storeKey = (string) $storeKey;
        $store = $this->stores->getStore($storeKey);
        $vkn = $store instanceof StoreContext ? trim((string) $store->vknTckn) : '';

        return (string) ($vkn !== '' ? $vkn : ('UNASSIGNED:' . $storeKey));
    }

    /**
     * @param list<StoreContext> $stores
     */
    private function assertSingleVkn(array $stores): void
    {
        $seen = [];
        foreach ($stores as $store) {
            $vkn = trim((string) $store->vknTckn);
            $key = (string) ($vkn !== '' ? $vkn : ('UNASSIGNED:' . (string) $store->storeKey));
            $seen[$key] = true;
        }
        if (count($seen) > 1) {
            throw new \RuntimeException('Different VKN values cannot share one CSV file.');
        }
    }

    /**
     * @param list<string> $storeKeys
     */
    private function csvFilename(string $role, string $vkn, array $storeKeys): string
    {
        $vkn = (string) $vkn;
        $storeKeys = array_map('strval', $storeKeys);
        $safeVkn = preg_replace('/[^A-Za-z0-9_-]+/', '-', $vkn) ?: 'vkn';
        $safeStore = preg_replace('/[^A-Za-z0-9_-]+/', '-', implode('-', $storeKeys)) ?: 'store';

        return 'etbis-' . $role . '-vkn-' . $safeVkn . '-' . $safeStore . '-' . date('Ymd') . '.csv';
    }

    /**
     * @param list<string> $storeKeys
     * @param list<array<string, mixed>> $alerts
     * @param list<array<string, string>> $vendorWarnings
     * @return list<array<string, string>>
     */
    private function setupChecklist(array $storeKeys, array $alerts, array $vendorWarnings): array
    {
        $identityOk = true;
        $identityPartial = false;
        foreach ($storeKeys as $storeKey) {
            $store = $this->stores->getStore($storeKey);
            $vkn = $store instanceof StoreContext ? trim($store->vknTckn) : '';
            $kep = $store instanceof StoreContext ? trim($store->kep) : '';
            if ($vkn === '' || $kep === '') {
                $identityOk = false;
            }
            if ($vkn !== '' || $kep !== '') {
                $identityPartial = true;
            }
        }
        if ($storeKeys === []) {
            $identityOk = false;
        }

        $role = $this->currentRole();
        $templateImported = $this->hasCustomTemplate($role, $storeKeys[0] ?? null);
        $needsTemplate = $this->templateIdForRole($role) !== null;

        $step1 = [
            'icon' => '✅',
            'status' => 'ok',
            'title' => '1. Adım: Tam kurulum paketini yükleyin',
            'detail' => 'EBSİS çekirdek paketi yüklü.',
        ];

        if ($identityOk) {
            $step2 = [
                'icon' => '✅',
                'status' => 'ok',
                'title' => '2. Adım: Mağaza kimliğini doğrulayın',
                'detail' => 'Geçerli mağazalarda VKN/TCKN ve KEP dolu.',
            ];
        } elseif ($identityPartial) {
            $step2 = [
                'icon' => '⚠️',
                'status' => 'warn',
                'title' => '2. Adım: Mağaza kimliğini doğrulayın',
                'detail' => 'Bazı mağazalarda VKN/TCKN veya KEP eksik. Modül ayarlarını tamamlayın.',
            ];
        } else {
            $step2 = [
                'icon' => '❌',
                'status' => 'fail',
                'title' => '2. Adım: Mağaza kimliğini doğrulayın',
                'detail' => 'VKN/TCKN ve KEP boş. Modül ayarlarından doldurun.',
            ];
        }

        if ($needsTemplate && !$templateImported) {
            $step3 = [
                'icon' => '⚠️',
                'status' => 'warn',
                'title' => '3. Adım: e-Devlet boş CSV şablonunu yükleyin',
                'detail' => 'Sütun başlıklarının eşleşmesi için e-Devlet’ten indirdiğiniz boş CSV şablonunu yükleyin.',
            ];
        } elseif ($vendorWarnings !== []) {
            $step3 = [
                'icon' => '⚠️',
                'status' => 'warn',
                'title' => '3. Adım: e-Devlet boş CSV şablonunu yükleyin',
                'detail' => 'Satıcı satırlarında tutar veya adet eksik. Dışa aktarmadan önce düzeltin.',
            ];
        } elseif ($alerts !== []) {
            $step3 = [
                'icon' => '⚠️',
                'status' => 'warn',
                'title' => '3. Adım: e-Devlet boş CSV şablonunu yükleyin',
                'detail' => 'Açık bir 30 günlük değişiklik uyarısı var. ETBİS’e bildirin, ardından CSV’yi dışa aktarın.',
            ];
        } else {
            $step3 = [
                'icon' => '✅',
                'status' => 'ok',
                'title' => '3. Adım: e-Devlet boş CSV şablonunu yükleyin',
                'detail' => $templateImported
                    ? 'e-Devlet CSV şablonu yüklendi. CSV’yi dışa aktarıp e-Devlet’e yükleyin.'
                    : 'CSV’yi dışa aktarıp e-Devlet’e yükleyin. Açık bir ETBİS API’si yoktur.',
            ];
        }

        return [$step1, $step2, $step3];
    }

    /**
     * @param list<string> $storeKeys
     * @return list<array<string, string>>
     */
    private function collectVendorWarnings(array $storeKeys): array
    {
        $from = new DateTimeImmutable(date('Y-m-01 00:00:00'));
        $to = new DateTimeImmutable(date('Y-m-t 23:59:59'));
        $warnings = [];
        foreach ($storeKeys as $storeKey) {
            $this->vendors->getVendors($storeKey, $from, $to);
            if (method_exists($this->vendors, 'getWarnings')) {
                foreach ($this->vendors->getWarnings() as $warning) {
                    $warnings[] = $warning;
                }
            }
        }

        return $warnings;
    }

    private function hasCustomTemplate(string $role, ?string $storeKey): bool
    {
        $templateId = $this->templateIdForRole($this->normalizeRole($role));
        if ($templateId === null) {
            return false;
        }

        try {
            $template = $this->templateRegistry()->get($templateId, $storeKey);

            return $template->isCustomOverride;
        } catch (\Throwable) {
            return false;
        }
    }

    private function templateForRole(string $role, ?string $storeKey = null): ?TemplateDefinition
    {
        $templateId = $this->templateIdForRole($role);
        if ($templateId === null) {
            return null;
        }

        return $this->templateRegistry()->get($templateId, $storeKey);
    }

    private function templateIdForRole(string $role): ?string
    {
        return match ($role) {
            'hs_export' => 'cross_border_annual',
            'ahs' => 'ahs_monthly_vendors',
            'infrastructure' => 'infrastructure_monthly',
            default => null,
        };
    }

    private function templateRegistry(): TemplateRegistry
    {
        return new TemplateRegistry(null, $this->config);
    }

    /**
     * @return list<string>
     */
    private function headersForRole(string $role): array
    {
        $template = $this->templateForRole($role);
        if ($template instanceof TemplateDefinition) {
            return $template->getHeaders();
        }

        return ['DONEM_YIL', 'DONEM_AY', 'MAGAZA', 'ISLEM_ADEDI', 'TOPLAM_TUTAR_TRY'];
    }

    /**
     * @return list<string>
     */
    private function columnKeysForRole(string $role): array
    {
        $template = $this->templateForRole($role);
        if ($template instanceof TemplateDefinition) {
            return $template->getColumnKeys();
        }

        return ['period_year', 'period_month', 'store_key', 'order_count', 'net_amount_try'];
    }

    /**
     * @return array{valid: bool, errors: list<string>, warnings: list<string>}
     */
    private function validateHsCsv(string $csv): array
    {
        $headers = $this->headersForRole('hs');
        $lines = preg_split("/\r\n|\n|\r/", str_replace(["\r\n", "\r"], "\n", $csv)) ?: [];
        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        $errors = [];
        $warnings = [];
        if ($lines === [] || trim((string) ($lines[0] ?? '')) === '') {
            $errors[] = 'CSV is empty.';
        } else {
            $header = array_map('trim', str_getcsv((string) $lines[0], ','));
            if ($header !== $headers) {
                $errors[] = 'Header does not match the HS fallback template.';
            }
            foreach ($lines as $index => $line) {
                if ($index === 0) {
                    continue;
                }
                if (trim((string) $line) === '') {
                    $errors[] = 'Blank lines are not allowed.';
                    continue;
                }
                if (preg_match('/\d+,\d+/', (string) $line) === 1 && preg_match('/\d+\.\d+/', (string) $line) !== 1) {
                    $errors[] = 'Comma decimal separator is not allowed on line ' . ($index + 1) . '.';
                }
            }
            if (count($lines) === 1) {
                $warnings[] = 'Empty period: header-only CSV is valid.';
            }
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param list<mixed> $issues
     * @return list<string>
     */
    private function stringifyIssues(array $issues): array
    {
        $messages = [];
        foreach ($issues as $issue) {
            if (is_string($issue)) {
                $messages[] = $issue;
                continue;
            }
            if (is_array($issue)) {
                $line = isset($issue['line']) ? 'L' . $issue['line'] . ': ' : '';
                $column = isset($issue['column']) && $issue['column'] !== null && $issue['column'] !== ''
                    ? '[' . $issue['column'] . '] '
                    : '';
                $messages[] = $line . $column . (string) ($issue['message'] ?? json_encode($issue, JSON_UNESCAPED_UNICODE));
                continue;
            }
            $messages[] = (string) $issue;
        }

        return $messages;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pendingChangeAlerts(string $storeKey): array
    {
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'ebsis_change_event`
             WHERE `store_key` = \'' . pSQL($storeKey) . '\'
               AND `acknowledged` = 0
             ORDER BY `deadline_at` ASC'
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function calendarItems(): array
    {
        $calendar = new ComplianceCalendar(null, $this->config);
        $now = new DateTimeImmutable('now');
        $items = [];

        foreach ($this->contextStoreKeys() as $storeKey) {
            $store = $this->stores->getStore($storeKey);
            if (!$store instanceof StoreContext) {
                continue;
            }
            $pending = $this->loadPendingChangeEvents($storeKey);
            foreach ($calendar->buildReminders($store, $now, $pending) as $reminder) {
                $items[] = $reminder->toArray();
            }
        }

        return $items;
    }

    /**
     * @return list<ChangeEvent>
     */
    private function loadPendingChangeEvents(string $storeKey): array
    {
        $events = [];
        foreach ($this->pendingChangeAlerts($storeKey) as $row) {
            $events[] = new ChangeEvent(
                storeKey: $storeKey,
                field: (string) ($row['field_name'] ?? ''),
                previousValue: (string) ($row['old_value'] ?? ''),
                currentValue: (string) ($row['new_value'] ?? ''),
                detectedAt: new DateTimeImmutable((string) ($row['detected_at'] ?? 'now')),
                dueAt: new DateTimeImmutable((string) ($row['deadline_at'] ?? 'now')),
            );
        }

        return $events;
    }

    private function persistChangeEvent(string $storeKey, ChangeEvent $event): void
    {
        $scope = ShopKey::scopeFromShopId(ShopKey::toShopId($storeKey));

        Db::getInstance()->insert('ebsis_change_event', [
            'id_shop' => (int) $scope['id_shop'],
            'id_shop_group' => (int) $scope['id_shop_group'],
            'store_key' => pSQL($storeKey),
            'field_name' => pSQL($event->field),
            'old_value' => pSQL($this->stringify($event->previousValue), true),
            'new_value' => pSQL($this->stringify($event->currentValue), true),
            'detected_at' => pSQL($event->detectedAt->format('Y-m-d H:i:s')),
            'deadline_at' => pSQL($event->dueAt->format('Y-m-d H:i:s')),
            'acknowledged' => 0,
        ]);
    }

    /**
     * @return list<array{location: string, content: string, path: string}>
     */
    private function collectScanDocuments(string $storeKey): array
    {
        $shopId = ShopKey::toShopId($storeKey);
        $scope = ShopKey::scopeFromShopId($shopId);
        $idLang = (int) Configuration::get('PS_LANG_DEFAULT');
        $documents = [];

        $cmsPages = CMS::listCms($idLang, false, true);
        if (is_array($cmsPages)) {
            foreach ($cmsPages as $page) {
                $cms = new CMS((int) $page['id_cms'], $idLang, $shopId);
                if (\Validate::isLoadedObject($cms)) {
                    $documents[] = [
                        'location' => 'cms:' . (int) $cms->id,
                        'content' => (string) $cms->content,
                        'path' => '',
                    ];
                }
            }
        }

        $theme = (string) (Context::getContext()->shop->theme_name ?? '');
        $themeDir = defined('_PS_THEME_DIR_') ? _PS_THEME_DIR_ : (_PS_ROOT_DIR_ . '/themes/' . $theme . '/');
        foreach (['templates/_partials/footer.tpl', 'footer.tpl', 'templates/layouts/layout-both-columns.tpl'] as $relative) {
            $path = $themeDir . $relative;
            if (is_file($path)) {
                $documents[] = [
                    'location' => 'theme:' . $relative,
                    'content' => '',
                    'path' => $path,
                ];
            }
        }

        $documents[] = [
            'location' => 'config:PS_SHOP_DOMAIN',
            'content' => (string) Configuration::get('PS_SHOP_DOMAIN', null, $scope['id_shop_group'], $scope['id_shop']),
            'path' => '',
        ];

        return $documents;
    }

    /**
     * @param list<string> $keys
     * @return list<StoreContext>
     */
    private function loadStores(array $keys): array
    {
        $stores = [];
        foreach ($keys as $key) {
            $store = $this->stores->getStore($key);
            if ($store instanceof StoreContext) {
                $stores[] = $store;
            }
        }

        return $stores;
    }

    private function withinShop(int $shopId, callable $callback): void
    {
        $previousContext = Shop::getContext();
        $previousShopId = (int) Shop::getContextShopID(true);
        $previousGroupId = (int) Shop::getContextShopGroupID(true);

        Shop::setContext(Shop::CONTEXT_SHOP, $shopId);
        try {
            $callback();
        } finally {
            if ($previousContext === Shop::CONTEXT_ALL) {
                Shop::setContext(Shop::CONTEXT_ALL);
            } elseif ($previousContext === Shop::CONTEXT_GROUP) {
                Shop::setContext(Shop::CONTEXT_GROUP, $previousGroupId);
            } else {
                Shop::setContext(Shop::CONTEXT_SHOP, $previousShopId > 0 ? $previousShopId : $shopId);
            }
        }
    }

    private function moduleEnabledOnShop(int $idModule, int $shopId): bool
    {
        $found = Db::getInstance()->getValue(
            'SELECT `id_module` FROM `' . _DB_PREFIX_ . 'module_shop`
             WHERE `id_module` = ' . (int) $idModule . ' AND `id_shop` = ' . (int) $shopId
        );

        return (int) $found === $idModule;
    }

    private function carrierEnabledOnShop(int $idCarrier, int $shopId): bool
    {
        $found = Db::getInstance()->getValue(
            'SELECT `id_carrier` FROM `' . _DB_PREFIX_ . 'carrier_shop`
             WHERE `id_carrier` = ' . (int) $idCarrier . ' AND `id_shop` = ' . (int) $shopId
        );

        return (int) $found === $idCarrier;
    }

    private function normalizeRole(string $role): string
    {
        $role = strtolower(trim($role));

        return in_array($role, self::ROLES, true) ? $role : 'hs';
    }

    private function stringify(mixed $value): string
    {
        if (is_array($value) || is_object($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return (string) $value;
    }
}
