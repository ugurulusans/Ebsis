<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Service;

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
        $alerts = [];
        foreach ($storeKeys as $storeKey) {
            $alerts = array_merge($alerts, $this->pendingChangeAlerts($storeKey));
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
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, csv: string, role: string, consolidated: bool, store_keys: list<string>}
     */
    public function buildReport(
        string $role,
        ?string $storeKey,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        bool $consolidated
    ): array {
        $role = $this->normalizeRole($role);
        $keys = $consolidated || $storeKey === null || $storeKey === ''
            ? $this->contextStoreKeys()
            : [$storeKey];

        $rows = match ($role) {
            'hs_export' => $this->buildCrossBorderRows($keys, (int) $from->format('Y'), $consolidated),
            'ahs' => $this->buildAhsRows($keys, $from, $to),
            'infrastructure' => $this->buildInfrastructureRows($keys, $from, $to),
            default => $this->buildHsRows($keys, $from, $to),
        };

        $csv = $this->exportCsv($role, $rows, $storeKey);

        return [
            'rows' => $rows,
            'csv' => $csv,
            'role' => $role,
            'consolidated' => $consolidated,
            'store_keys' => $keys,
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

        return new ConfigSnapshot(
            storeKey: $storeKey,
            capturedAt: new DateTimeImmutable('now'),
            domain: strtolower(trim((string) Configuration::get('PS_SHOP_DOMAIN', null, $scope['id_shop_group'], $scope['id_shop']))),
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
            ],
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
    private function buildCrossBorderRows(array $storeKeys, int $year, bool $consolidated): array
    {
        $stores = $this->loadStores($storeKeys);
        $builder = new CrossBorderReportBuilder($this->orders, $this->rates);
        $rows = [];

        if ($consolidated) {
            foreach ($builder->buildConsolidatedByVkn($stores, $year) as $vknRows) {
                foreach ($builder->toTemplateRows($vknRows) as $row) {
                    $rows[] = $row;
                }
            }

            return $rows;
        }

        if (count($stores) === 1) {
            return $builder->toTemplateRows($builder->buildForStore($stores[0], $year));
        }

        foreach ($builder->buildPerStore($stores, $year) as $storeRows) {
            foreach ($builder->toTemplateRows($storeRows) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param list<string> $storeKeys
     * @return list<array<string, mixed>>
     */
    private function buildAhsRows(array $storeKeys, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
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

    private function templateForRole(string $role, ?string $storeKey = null): ?TemplateDefinition
    {
        $templateId = match ($role) {
            'hs_export' => 'cross_border_annual',
            'ahs' => 'ahs_monthly_vendors',
            'infrastructure' => 'infrastructure_monthly',
            default => null,
        };

        if ($templateId === null) {
            return null;
        }

        return $this->templateRegistry()->get($templateId, $storeKey);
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
