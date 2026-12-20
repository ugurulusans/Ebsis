<?php

declare(strict_types=1);

namespace Opencart\Admin\Controller\Extension\EbsisCompliance\Module;

require_once dirname(__DIR__, 3) . '/system/library/ebsis/bootstrap.php';

use Ebsis\Core\Models\ConfigSnapshot;
use Ebsis\Core\Services\ChangeDetector;
use Ebsis\Core\Services\ComplianceCalendar;
use Ebsis\Core\Services\CrossBorderReportBuilder;
use Ebsis\Core\Services\CsvExporter;
use Ebsis\Core\Services\CsvValidator;
use Ebsis\Core\Services\LegacyQrScanner;
use Ebsis\Core\Services\TemplateRegistry;
use Ebsis\Core\Services\Updater;
use Ebsis\OpenCart4\Adapters\OpenCart4ConfigStorage;
use Ebsis\OpenCart4\Adapters\OpenCart4ExchangeRateProvider;
use Ebsis\OpenCart4\Adapters\OpenCart4OrderProvider;
use Ebsis\OpenCart4\Adapters\OpenCart4StoreRepository;
use Ebsis\OpenCart4\Adapters\OpenCart4UpdateFeedClient;
use Ebsis\OpenCart4\Adapters\OpenCart4VendorProvider;
use Ebsis\OpenCart4\Bootstrap;

/**
 * OpenCart 4.x Admin Controller for EBSIS ETBIS Compliance.
 *
 * Route separator compatibility:
 * - OpenCart 4.0.2.0+ / 4.1.x uses `.` (dot) as the controller method separator
 *   e.g. `extension/ebsis_compliance/module/ebsis_compliance.save`
 * - OpenCart 4.0.0.0 - 4.0.1.x uses `|` (pipe)
 *   e.g. `extension/ebsis_compliance/module/ebsis_compliance|save`
 * `Bootstrap::actionRoute()` dynamically selects the right separator based on `VERSION`.
 */
class EbsisCompliance extends \Opencart\System\Engine\Controller
{
    private const ROUTE_BASE = 'extension/ebsis_compliance/module/ebsis_compliance';
    private const EVENT_CODE_MENU = 'ebsis_compliance_menu';
    private const EVENT_CODE_SETTINGS = 'ebsis_compliance_setting_watch';
    private const SUPPORTED_ROLES = ['hs', 'hs_export', 'ahs', 'infrastructure'];

    public function __construct(\Opencart\System\Engine\Registry $registry)
    {
        parent::__construct($registry);
        Bootstrap::init();
    }

    public function install(): void
    {
        $this->load->model(self::ROUTE_BASE);
        $this->load->model('setting/event');

        $this->model_extension_ebsis_compliance_module_ebsis_compliance->install();

        // Register admin sidebar menu & setting watcher events (no core file overrides in OC4)
        $this->registerEvent(
            self::EVENT_CODE_MENU,
            'Injects EBSIS ETBIS Compliance shortcut into admin sidebar menu',
            'admin/view/common/column_left/before',
            Bootstrap::actionRoute('onColumnLeft')
        );

        $this->registerEvent(
            self::EVENT_CODE_SETTINGS,
            'Detects ETBIS-relevant store/payment/shipping setting changes (30-day rule)',
            'admin/model/setting/setting/editSetting/after',
            Bootstrap::actionRoute('onSettingSaved')
        );
    }

    public function uninstall(): void
    {
        $this->load->model(self::ROUTE_BASE);
        $this->load->model('setting/event');

        $this->model_setting_event->deleteEventByCode(self::EVENT_CODE_MENU);
        $this->model_setting_event->deleteEventByCode(self::EVENT_CODE_SETTINGS);
        $this->model_extension_ebsis_compliance_module_ebsis_compliance->uninstall(false);
    }

    public function upgrade(): void
    {
        $this->load->language(self::ROUTE_BASE);
        $this->load->model(self::ROUTE_BASE);

        $json = [];
        if (!$this->user->hasPermission('modify', self::ROUTE_BASE)) {
            $json['error'] = $this->language->get('error_permission');
        } else {
            $storeId = isset($this->request->get['store_id']) ? max(0, (int) $this->request->get['store_id']) : 0;
            $result = $this->model_extension_ebsis_compliance_module_ebsis_compliance->upgrade($storeId);
            $json['result'] = $result;
            $json['success'] = $result['errors'] === []
                ? $this->language->get('text_migration_success')
                : implode('; ', $result['errors']);
        }

        $this->outputJson($json);
    }

    public function index(): void
    {
        $this->load->language(self::ROUTE_BASE);
        $this->load->model(self::ROUTE_BASE);

        $this->document->setTitle($this->language->get('heading_title'));

        $storeId = isset($this->request->get['store_id']) ? max(0, (int) $this->request->get['store_id']) : 0;
        $storeKey = (string) $storeId;
        $userToken = (string) $this->session->data['user_token'];

        $configStorage = new OpenCart4ConfigStorage($this->db, DB_PREFIX);
        $storeRepo = new OpenCart4StoreRepository($this->db, $this->config, DB_PREFIX);
        $settings = $this->loadEffectiveSettings($storeKey, $configStorage);

        $data = [];
        $data['heading_title'] = $this->language->get('heading_title');
        $data['user_token'] = $userToken;
        $data['store_id'] = $storeId;
        $data['stores'] = $storeRepo->getStoresAsArray();
        $data['settings'] = $settings;
        $data['roles'] = [
            'hs' => $this->language->get('role_hs'),
            'hs_export' => $this->language->get('role_hs_export'),
            'ahs' => $this->language->get('role_ahs'),
            'infrastructure' => $this->language->get('role_infrastructure'),
        ];

        $data['core_available'] = Bootstrap::isCoreAvailable();
        $data['core_error'] = Bootstrap::getCoreLoadError();
        $data['core_version'] = Bootstrap::getCoreVersion();
        $data['module_version'] = Bootstrap::MODULE_VERSION;
        $data['platform_version'] = defined('VERSION') ? (string) VERSION : '4.0.2+';
        $data['route_separator'] = Bootstrap::routeSeparator();
        $data['php_version'] = PHP_VERSION;

        $data['breadcrumbs'] = [
            [
                'text' => $this->language->get('text_home'),
                'href' => $this->url->link('common/dashboard', 'user_token=' . $userToken),
            ],
            [
                'text' => $this->language->get('text_extension'),
                'href' => $this->url->link('marketplace/extension', 'user_token=' . $userToken . '&type=module'),
            ],
            [
                'text' => $this->language->get('heading_title'),
                'href' => $this->url->link(self::ROUTE_BASE, 'user_token=' . $userToken . '&store_id=' . $storeId),
            ],
        ];

        $data['save'] = $this->url->link(Bootstrap::actionRoute('save'), 'user_token=' . $userToken . '&store_id=' . $storeId);
        $data['back'] = $this->url->link('marketplace/extension', 'user_token=' . $userToken . '&type=module');
        $data['store_switch_base_url'] = $this->url->link(self::ROUTE_BASE, 'user_token=' . $userToken);

        $data['url_generate_report'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('generateReport'), 'user_token=' . $userToken . '&store_id=' . $storeId));
        $data['url_download_csv'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('downloadCsv'), 'user_token=' . $userToken . '&store_id=' . $storeId));
        $data['url_acknowledge_alert'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('acknowledgeAlert'), 'user_token=' . $userToken . '&store_id=' . $storeId));
        $data['url_scan_legacy_qr'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('scanLegacyQr'), 'user_token=' . $userToken . '&store_id=' . $storeId));
        $data['url_check_update'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('checkUpdate'), 'user_token=' . $userToken . '&store_id=' . $storeId));
        $data['url_upgrade'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('upgrade'), 'user_token=' . $userToken . '&store_id=' . $storeId));

        $data['order_statuses'] = $this->model_extension_ebsis_compliance_module_ebsis_compliance->getOrderStatuses();
        $data['change_events'] = $this->model_extension_ebsis_compliance_module_ebsis_compliance->getChangeEvents($storeId);
        $data['pending_alert_count'] = count(array_filter(
            $data['change_events'],
            static fn (array $ev): bool => ($ev['status'] ?? '') === 'pending'
        ));
        $data['snapshots'] = $this->model_extension_ebsis_compliance_module_ebsis_compliance->getSnapshots($storeId, 15);
        $data['archives'] = $this->model_extension_ebsis_compliance_module_ebsis_compliance->getArchives($storeId, 20);
        $data['pending_migrations'] = $this->model_extension_ebsis_compliance_module_ebsis_compliance->getPendingMigrations(0);
        $data['migration_history'] = $this->model_extension_ebsis_compliance_module_ebsis_compliance->getMigrationHistory(0);
        $data['calendar_items'] = $this->buildComplianceCalendarItems((string) $settings['role']);
        $data['report_year'] = (int) date('Y') - 1;
        $data['report_month'] = date('Y-m', strtotime('first day of last month'));

        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');

        $this->response->setOutput($this->load->view(self::ROUTE_BASE, $data));
    }

    /**
     * OpenCart 4 AJAX settings save endpoint with snapshot capture & 30-day change detection.
     */
    public function save(): void
    {
        $this->load->language(self::ROUTE_BASE);
        $this->load->model(self::ROUTE_BASE);

        $json = [];
        if (!$this->user->hasPermission('modify', self::ROUTE_BASE)) {
            $json['error'] = $this->language->get('error_permission');
        }

        if ($json === []) {
            $storeId = isset($this->request->post['store_id'])
                ? max(0, (int) $this->request->post['store_id'])
                : (isset($this->request->get['store_id']) ? max(0, (int) $this->request->get['store_id']) : 0);

            $configStorage = new OpenCart4ConfigStorage($this->db, DB_PREFIX);
            $this->saveStoreConfiguration($storeId, $configStorage);
            $json['success'] = $this->language->get('text_success');
        }

        $this->outputJson($json);
    }

    public function generateReport(): void
    {
        $this->load->language(self::ROUTE_BASE);
        $this->load->model(self::ROUTE_BASE);

        if (!$this->user->hasPermission('modify', self::ROUTE_BASE)) {
            $this->outputJson(['error' => $this->language->get('error_permission')]);
            return;
        }

        $storeId = isset($this->request->get['store_id']) ? max(0, (int) $this->request->get['store_id']) : 0;
        $storeKey = (string) $storeId;
        $reportType = (string) ($this->request->post['report_type'] ?? 'hs_export_annual');
        $year = isset($this->request->post['year']) ? max(2018, min(2100, (int) $this->request->post['year'])) : ((int) date('Y') - 1);
        $month = (string) ($this->request->post['month'] ?? date('Y-m', strtotime('first day of last month')));

        try {
            $configStorage = new OpenCart4ConfigStorage($this->db, DB_PREFIX);
            $overrides = $this->parseRateOverrides((string) $configStorage->get($storeKey, 'exchange_rate_overrides', ''));
            $exchangeProvider = new OpenCart4ExchangeRateProvider($this->db, DB_PREFIX, $overrides);
            $orderProvider = new OpenCart4OrderProvider($this->db, $this->config, DB_PREFIX, $exchangeProvider, $configStorage);
            $vendorProvider = new OpenCart4VendorProvider($this->db, DB_PREFIX, $configStorage);

            if ($reportType === 'hs_export_annual') {
                $from = new \DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year));
                $to = new \DateTimeImmutable(sprintf('%04d-12-31 23:59:59', $year));
                $periodLabel = (string) $year;
                $filename = sprintf('etbis-e-ihracat-store%d-%04d.csv', $storeId, $year);
                [$headers, $rows] = $this->buildCrossBorderMatrix($storeKey, $from, $to, $orderProvider, $exchangeProvider);
            } elseif ($reportType === 'ahs_monthly') {
                [$from, $to, $periodLabel] = $this->resolveMonthBounds($month);
                $filename = sprintf('etbis-ahs-store%d-%s.csv', $storeId, $periodLabel);
                [$headers, $rows] = $this->buildAhsMonthlyRows($storeKey, $from, $to, $vendorProvider);
            } else {
                [$from, $to, $periodLabel] = $this->resolveMonthBounds($month);
                $filename = sprintf('etbis-altyapi-store%d-%s.csv', $storeId, $periodLabel);
                [$headers, $rows] = $this->buildInfrastructureMonthlyRows($storeId, $periodLabel, $configStorage);
            }

            $csvContent = $this->exportToCsv($headers, $rows);
            $validation = $this->validateCsvContent($csvContent, $headers);

            $archiveId = $this->model_extension_ebsis_compliance_module_ebsis_compliance->saveArchive($storeId, [
                'report_type' => $reportType,
                'period_label' => $periodLabel,
                'filename' => $filename,
                'row_count' => count($rows),
                'csv_content' => $csvContent,
                'validation_status' => $validation['valid'] ? 'valid' : 'invalid',
                'validation_notes' => implode('; ', $validation['errors']),
            ]);

            $this->outputJson([
                'success' => true,
                'archive_id' => $archiveId,
                'filename' => $filename,
                'period_label' => $periodLabel,
                'row_count' => count($rows),
                'headers' => $headers,
                'preview_rows' => array_slice($rows, 0, 25),
                'validation' => $validation,
                'empty_period_notice' => count($rows) === 0 ? $this->language->get('text_empty_period_csv') : '',
                'download_url' => str_replace(
                    '&amp;',
                    '&',
                    $this->url->link(
                        Bootstrap::actionRoute('downloadCsv'),
                        'user_token=' . $this->session->data['user_token'] . '&store_id=' . $storeId . '&archive_id=' . $archiveId
                    )
                ),
            ]);
        } catch (\Throwable $e) {
            $this->outputJson(['error' => $e->getMessage()]);
        }
    }

    public function downloadCsv(): void
    {
        $this->load->language(self::ROUTE_BASE);
        $this->load->model(self::ROUTE_BASE);

        if (!$this->user->hasPermission('access', self::ROUTE_BASE)) {
            $this->response->addHeader('HTTP/1.1 403 Forbidden');
            $this->response->setOutput($this->language->get('error_permission'));
            return;
        }

        $storeId = isset($this->request->get['store_id']) ? max(0, (int) $this->request->get['store_id']) : 0;
        $archiveId = isset($this->request->get['archive_id']) ? max(0, (int) $this->request->get['archive_id']) : 0;

        $archive = $this->model_extension_ebsis_compliance_module_ebsis_compliance->getArchiveById($storeId, $archiveId);
        if ($archive === null) {
            $this->response->addHeader('HTTP/1.1 404 Not Found');
            $this->response->setOutput($this->language->get('error_archive_not_found'));
            return;
        }

        $safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string) $archive['filename']) ?: 'etbis-report.csv';

        $this->response->addHeader('Content-Type: text/csv; charset=utf-8');
        $this->response->addHeader('Content-Disposition: attachment; filename="' . $safeFilename . '"');
        $this->response->addHeader('X-Content-Type-Options: nosniff');
        $this->response->setOutput((string) $archive['csv_content']);
    }

    public function acknowledgeAlert(): void
    {
        $this->load->language(self::ROUTE_BASE);
        $this->load->model(self::ROUTE_BASE);

        $json = [];
        if (!$this->user->hasPermission('modify', self::ROUTE_BASE)) {
            $json['error'] = $this->language->get('error_permission');
        } else {
            $storeId = isset($this->request->get['store_id']) ? max(0, (int) $this->request->get['store_id']) : 0;
            $eventId = isset($this->request->post['event_id']) ? max(0, (int) $this->request->post['event_id']) : 0;
            $note = trim((string) ($this->request->post['note'] ?? 'e-Devlet uzerinden bildirildi'));

            if ($eventId > 0) {
                $this->model_extension_ebsis_compliance_module_ebsis_compliance->acknowledgeChangeEvent($storeId, $eventId, $note);
                $json['success'] = $this->language->get('text_alert_acknowledged');
            } else {
                $json['error'] = $this->language->get('error_invalid_event');
            }
        }

        $this->outputJson($json);
    }

    public function scanLegacyQr(): void
    {
        $this->load->language(self::ROUTE_BASE);
        $this->load->model(self::ROUTE_BASE);

        if (!$this->user->hasPermission('access', self::ROUTE_BASE)) {
            $this->outputJson(['error' => $this->language->get('error_permission')]);
            return;
        }

        $storeId = isset($this->request->get['store_id']) ? max(0, (int) $this->request->get['store_id']) : 0;
        $sources = $this->model_extension_ebsis_compliance_module_ebsis_compliance->collectLegacyQrSources($storeId);
        $findings = $this->runLegacyQrScanner($sources);

        $this->outputJson([
            'success' => true,
            'store_id' => $storeId,
            'scanned_sources_count' => count($sources),
            'findings_count' => count($findings),
            'findings' => $findings,
            'deprecation_notice' => $this->language->get('text_qr_deprecation_notice'),
        ]);
    }

    public function checkUpdate(): void
    {
        $this->load->language(self::ROUTE_BASE);

        if (!$this->user->hasPermission('access', self::ROUTE_BASE)) {
            $this->outputJson(['error' => $this->language->get('error_permission')]);
            return;
        }

        $storeId = isset($this->request->get['store_id']) ? max(0, (int) $this->request->get['store_id']) : 0;
        $storeKey = (string) $storeId;
        $configStorage = new OpenCart4ConfigStorage($this->db, DB_PREFIX);

        $feedUrl = trim((string) ($this->request->post['feed_url'] ?? $configStorage->get($storeKey, 'update_feed_url', '')));
        $channel = trim((string) ($this->request->post['channel'] ?? $configStorage->get($storeKey, 'update_channel', 'stable')));
        if (!in_array($channel, ['stable', 'beta'], true)) {
            $channel = 'stable';
        }

        if ($feedUrl === '') {
            $this->outputJson(['error' => $this->language->get('error_update_feed_missing')]);
            return;
        }

        try {
            $client = new OpenCart4UpdateFeedClient($feedUrl);
            $currentVersion = Bootstrap::MODULE_VERSION;
            $platformVersion = defined('VERSION') ? (string) VERSION : '4.0.2.0';
            $coreVersion = Bootstrap::getCoreVersion();

            if (class_exists(Updater::class)) {
                $updater = new Updater($client);
                $coreCheck = $updater->checkForUpdate(
                    $currentVersion,
                    'opencart-4x',
                    $channel,
                    PHP_VERSION,
                    $platformVersion,
                    $coreVersion
                );
                $manifest = (array) $coreCheck['manifest_entry'];
                $updateAvailable = (bool) $coreCheck['update_available'];
                $compatible = (bool) $coreCheck['compatible'];
                $incompatibilityReasons = (array) $coreCheck['incompatibility_reasons'];
            } else {
                $manifest = $client->fetchManifest($channel);
                $updateAvailable = version_compare((string) $manifest['version'], $currentVersion, '>');
                $incompatibilityReasons = [];
            }

            $phpCompatible = version_compare(PHP_VERSION, (string) ($manifest['min_php'] ?? '8.1.0'), '>=');
            $platformCompatible = version_compare($platformVersion, (string) ($manifest['min_platform_version'] ?? '0.0.0'), '>=');
            $coreCompatible = version_compare($coreVersion, (string) ($manifest['min_core_version'] ?? '0.1.0'), '>=');
            if (!isset($compatible)) {
                $compatible = $phpCompatible && $platformCompatible && $coreCompatible;
            }

            $this->outputJson([
                'success' => true,
                'current_version' => $currentVersion,
                'update_available' => $updateAvailable,
                'compatible' => $compatible,
                'incompatibility_reasons' => $incompatibilityReasons,
                'checks' => [
                    'php' => $phpCompatible,
                    'platform' => $platformCompatible,
                    'core' => $coreCompatible,
                ],
                'manifest' => $manifest,
            ]);
        } catch (\Throwable $e) {
            $this->outputJson(['error' => $e->getMessage()]);
        }
    }

    /**
     * OpenCart 4 Event hook: `admin/view/common/column_left/before`.
     * Adds ETBIS Compliance link to admin sidebar without modifying core files.
     *
     * @param string $route
     * @param array<string, mixed> $args
     */
    public function onColumnLeft(string &$route, array &$args): void
    {
        if (!$this->user->hasPermission('access', self::ROUTE_BASE)) {
            return;
        }

        $this->load->language(self::ROUTE_BASE);

        $args['menus'][] = [
            'id' => 'menu-ebsis-compliance',
            'icon' => 'fa-solid fa-shield-halved',
            'name' => $this->language->get('menu_ebsis_compliance'),
            'href' => $this->url->link(self::ROUTE_BASE, 'user_token=' . $this->session->data['user_token']),
            'children' => [],
        ];
    }

    /**
     * OpenCart 4 Event hook: `admin/model/setting/setting/editSetting/after`.
     *
     * @param string $route
     * @param array<int, mixed> $args
     * @param mixed $output
     */
    public function onSettingSaved(string &$route, array &$args, mixed &$output): void
    {
        $code = isset($args[0]) ? (string) $args[0] : '';
        $storeId = isset($args[2]) ? max(0, (int) $args[2]) : 0;

        if (
            $code !== 'config'
            && !str_starts_with($code, 'payment_')
            && !str_starts_with($code, 'shipping_')
        ) {
            return;
        }

        $this->load->model(self::ROUTE_BASE);
        $configStorage = new OpenCart4ConfigStorage($this->db, DB_PREFIX);
        $settings = $this->loadEffectiveSettings((string) $storeId, $configStorage);

        $snapshotPayload = $this->buildSnapshotPayload($storeId, $settings);
        $this->captureSnapshotAndDetectChanges($storeId, (string) $settings['role'], $snapshotPayload, $configStorage, 'event:' . $code);
    }

    private function registerEvent(string $code, string $description, string $trigger, string $action): void
    {
        $this->model_setting_event->deleteEventByCode($code);

        // OpenCart 4.0.1+ accepts an associative array; OpenCart 4.0.0 took positional arguments.
        if (defined('VERSION') && version_compare((string) VERSION, '4.0.1.0', '<')) {
            $this->model_setting_event->addEvent($code, $description, $trigger, $action, 1, 1);
            return;
        }

        $this->model_setting_event->addEvent([
            'code' => $code,
            'description' => $description,
            'trigger' => $trigger,
            'action' => $action,
            'status' => 1,
            'sort_order' => 1,
        ]);
    }

    private function saveStoreConfiguration(int $storeId, OpenCart4ConfigStorage $configStorage): void
    {
        $storeKey = (string) $storeId;
        $role = (string) ($this->request->post['role'] ?? 'hs');
        if (!in_array($role, self::SUPPORTED_ROLES, true)) {
            $role = 'hs';
        }

        $includedStatuses = $this->request->post['included_order_statuses'] ?? [];
        if (!is_array($includedStatuses)) {
            $includedStatuses = [];
        }
        $includedStatuses = array_values(array_unique(array_filter(array_map('intval', $includedStatuses), static fn (int $id): bool => $id > 0)));

        $fields = [
            'status' => !empty($this->request->post['status']) ? '1' : '0',
            'role' => $role,
            'company_title' => trim((string) ($this->request->post['company_title'] ?? '')),
            'vkn_tckn' => trim((string) ($this->request->post['vkn_tckn'] ?? '')),
            'mersis_no' => trim((string) ($this->request->post['mersis_no'] ?? '')),
            'kep_address' => trim((string) ($this->request->post['kep_address'] ?? '')),
            'store_domain' => trim((string) ($this->request->post['store_domain'] ?? '')),
            'payment_providers' => trim((string) ($this->request->post['payment_providers'] ?? '')),
            'cargo_providers' => trim((string) ($this->request->post['cargo_providers'] ?? '')),
            'warehouse_addresses' => trim((string) ($this->request->post['warehouse_addresses'] ?? '')),
            'bank_accounts' => trim((string) ($this->request->post['bank_accounts'] ?? '')),
            'included_order_statuses' => $includedStatuses,
            'exchange_rate_overrides' => trim((string) ($this->request->post['exchange_rate_overrides'] ?? '')),
            'update_channel' => in_array((string) ($this->request->post['update_channel'] ?? 'stable'), ['stable', 'beta'], true)
                ? (string) $this->request->post['update_channel']
                : 'stable',
            'update_feed_url' => trim((string) ($this->request->post['update_feed_url'] ?? '')),
        ];

        foreach ($fields as $key => $value) {
            $configStorage->set($storeKey, $key, $value);
        }

        $snapshotPayload = $this->buildSnapshotPayload($storeId, $fields);
        $username = method_exists($this->user, 'getUserName') ? (string) $this->user->getUserName() : 'admin';
        $this->captureSnapshotAndDetectChanges($storeId, $role, $snapshotPayload, $configStorage, $username);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function buildSnapshotPayload(int $storeId, array $settings): array
    {
        return [
            'store_id' => $storeId,
            'role' => (string) ($settings['role'] ?? 'hs'),
            'company_title' => (string) ($settings['company_title'] ?? ''),
            'vkn_tckn' => (string) ($settings['vkn_tckn'] ?? ''),
            'mersis_no' => (string) ($settings['mersis_no'] ?? ''),
            'kep_address' => (string) ($settings['kep_address'] ?? ''),
            'store_domain' => (string) ($settings['store_domain'] ?? ''),
            'payment_providers' => (string) ($settings['payment_providers'] ?? ''),
            'cargo_providers' => (string) ($settings['cargo_providers'] ?? ''),
            'warehouse_addresses' => (string) ($settings['warehouse_addresses'] ?? ''),
            'bank_accounts' => (string) ($settings['bank_accounts'] ?? ''),
            'active_payment_extensions' => $this->getActiveExtensions('payment'),
            'active_shipping_extensions' => $this->getActiveExtensions('shipping'),
        ];
    }

    /**
     * @param array<string, mixed> $newPayload
     */
    private function captureSnapshotAndDetectChanges(
        int $storeId,
        string $role,
        array $newPayload,
        OpenCart4ConfigStorage $configStorage,
        string $actor
    ): void {
        $previousRow = $this->model_extension_ebsis_compliance_module_ebsis_compliance->getLatestSnapshotRow($storeId);
        $newJson = (string) json_encode($newPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $newHash = hash('sha256', $newJson);

        if ($previousRow !== null && (string) ($previousRow['snapshot_hash'] ?? '') === $newHash) {
            return;
        }

        $previousPayload = $previousRow !== null
            ? (json_decode((string) ($previousRow['payload_json'] ?? '{}'), true) ?: [])
            : null;

        if (Bootstrap::isCoreAvailable() && class_exists(ConfigSnapshot::class)) {
            $paymentList = array_values(array_filter(array_map('trim', array_merge(
                explode(',', (string) ($newPayload['payment_providers'] ?? '')),
                (array) ($newPayload['active_payment_extensions'] ?? [])
            ))));
            $carrierList = array_values(array_filter(array_map('trim', array_merge(
                explode(',', (string) ($newPayload['cargo_providers'] ?? '')),
                (array) ($newPayload['active_shipping_extensions'] ?? [])
            ))));

            $newSnapshot = new ConfigSnapshot(
                storeKey: (string) $storeId,
                capturedAt: new \DateTimeImmutable('now'),
                domain: (string) ($newPayload['store_domain'] ?? ''),
                vknTckn: (string) ($newPayload['vkn_tckn'] ?? ''),
                mersis: (string) ($newPayload['mersis_no'] ?? ''),
                kep: (string) ($newPayload['kep_address'] ?? ''),
                role: $role,
                paymentProviders: $paymentList,
                carriers: $carrierList,
                extra: [
                    'created_by' => $actor,
                    'company_title' => (string) ($newPayload['company_title'] ?? ''),
                    'warehouse_addresses' => (string) ($newPayload['warehouse_addresses'] ?? ''),
                    'bank_accounts' => (string) ($newPayload['bank_accounts'] ?? ''),
                ],
            );

            $previousSnapshot = $configStorage->getLatestSnapshot((string) $storeId);
            if ($previousSnapshot !== null && $previousSnapshot->getFingerprint() === $newSnapshot->getFingerprint()) {
                return;
            }

            $configStorage->saveSnapshot($newSnapshot);

            if ($previousSnapshot !== null && class_exists(ChangeDetector::class)) {
                $detector = new ChangeDetector($configStorage, 30);
                $events = $detector->detectChanges($previousSnapshot, $newSnapshot);
                foreach ($events as $ev) {
                    $this->model_extension_ebsis_compliance_module_ebsis_compliance->recordChangeEvent($storeId, [
                        'field_key' => $ev->field,
                        'category' => 'etbis_profile',
                        'old_value' => $this->stringifyValue($ev->previousValue),
                        'new_value' => $this->stringifyValue($ev->currentValue),
                        'severity' => $ev->severity,
                        'detected_at' => $ev->detectedAt->format('Y-m-d H:i:s'),
                        'due_at' => $ev->dueAt->format('Y-m-d H:i:s'),
                        'note' => $ev->description,
                    ]);
                }
                return;
            }
        } else {
            $this->model_extension_ebsis_compliance_module_ebsis_compliance->saveSnapshotRow($storeId, $role, $newPayload, $actor);
        }

        if (is_array($previousPayload)) {
            $trackedFields = [
                'kep_address' => 'kep',
                'store_domain' => 'domain',
                'payment_providers' => 'payment',
                'active_payment_extensions' => 'payment',
                'cargo_providers' => 'cargo',
                'active_shipping_extensions' => 'cargo',
                'warehouse_addresses' => 'warehouse',
                'bank_accounts' => 'bank',
                'company_title' => 'company',
                'vkn_tckn' => 'company',
                'mersis_no' => 'company',
                'role' => 'role',
            ];

            foreach ($trackedFields as $field => $category) {
                $oldVal = $this->stringifyValue($previousPayload[$field] ?? '');
                $newVal = $this->stringifyValue($newPayload[$field] ?? '');
                if ($oldVal !== $newVal) {
                    $this->model_extension_ebsis_compliance_module_ebsis_compliance->recordChangeEvent($storeId, [
                        'field_key' => $field,
                        'category' => $category,
                        'old_value' => $oldVal,
                        'new_value' => $newVal,
                        'severity' => 'warning',
                        'note' => '30 gun icinde e-Devlet / ETBIS uzerinden bildiriniz.',
                    ]);
                }
            }
        }
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function buildCrossBorderMatrix(
        string $storeKey,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        OpenCart4OrderProvider $orderProvider,
        OpenCart4ExchangeRateProvider $exchangeProvider
    ): array {
        $headers = ['ulke_kodu', 'odeme_yontemi', 'siparis_adedi', 'toplam_tutar_try'];

        if (Bootstrap::isCoreAvailable() && class_exists(CrossBorderReportBuilder::class)) {
            $storeRepo = new OpenCart4StoreRepository($this->db, $this->config, DB_PREFIX);
            $storeContext = $storeRepo->getStore($storeKey);
            if ($storeContext !== null) {
                $builder = new CrossBorderReportBuilder($orderProvider, $exchangeProvider);
                $year = (int) $from->format('Y');
                $summaryRows = $builder->buildForStore($storeContext, $year);
                $templateRows = $builder->toTemplateRows($summaryRows);

                if (class_exists(TemplateRegistry::class)) {
                    $registry = new TemplateRegistry(null, new OpenCart4ConfigStorage($this->db, DB_PREFIX));
                    $template = $registry->get('cross_border_annual', $storeKey);
                    $headers = $template->getHeaders();
                    $orderedRows = [];
                    foreach ($templateRows as $rowAssoc) {
                        $ordered = [];
                        foreach ($template->columns as $col) {
                            $key = (string) ($col['key'] ?? '');
                            $ordered[] = (string) ($rowAssoc[$key] ?? '');
                        }
                        $orderedRows[] = $ordered;
                    }
                    return [$headers, $orderedRows];
                }
            }
        }

        $rawOrders = $orderProvider->fetchRawOrders($storeKey, $from, $to);
        $matrix = [];

        foreach ($rawOrders as $order) {
            if (empty($order['is_cross_border'])) {
                continue;
            }
            $country = (string) $order['country_code'];
            $payment = (string) $order['payment_method'];
            $key = $country . '|' . $payment;

            if (!isset($matrix[$key])) {
                $matrix[$key] = [
                    'country' => $country,
                    'payment' => $payment,
                    'count' => 0,
                    'amount_try' => 0.0,
                ];
            }
            $matrix[$key]['count']++;
            $matrix[$key]['amount_try'] += (float) $order['amount_try'];
        }

        ksort($matrix);
        $rows = [];
        foreach ($matrix as $entry) {
            $rows[] = [
                $entry['country'],
                $entry['payment'],
                (string) $entry['count'],
                number_format((float) $entry['amount_try'], 2, '.', ''),
            ];
        }

        return [$headers, $rows];
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function buildAhsMonthlyRows(
        string $storeKey,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        OpenCart4VendorProvider $vendorProvider
    ): array {
        $headers = ['satici_id', 'satici_unvani', 'vkn_tckn', 'siparis_adedi', 'brut_satis_try', 'komisyon_try'];

        if (Bootstrap::isCoreAvailable() && class_exists(TemplateRegistry::class)) {
            $registry = new TemplateRegistry(null, new OpenCart4ConfigStorage($this->db, DB_PREFIX));
            $template = $registry->get('ahs_monthly_vendors', $storeKey);
            $headers = $template->getHeaders();
            $vendorRecords = $vendorProvider->getVendors($storeKey, $from, $to);
            $rows = [];
            foreach ($vendorRecords as $record) {
                $assoc = $record->toTemplateRow();
                $ordered = [];
                foreach ($template->columns as $col) {
                    $key = (string) ($col['key'] ?? '');
                    $ordered[] = (string) ($assoc[$key] ?? '');
                }
                $rows[] = $ordered;
            }
            return [$headers, $rows];
        }

        $vendors = $vendorProvider->fetchRawVendorSummaries($storeKey, $from, $to);
        $rows = [];
        foreach ($vendors as $v) {
            $rows[] = [
                (string) $v['vendor_id'],
                (string) $v['name'],
                (string) $v['tax_id'],
                (string) $v['order_count'],
                number_format((float) $v['gross_amount_try'], 2, '.', ''),
                number_format((float) $v['commission_amount_try'], 2, '.', ''),
            ];
        }

        return [$headers, $rows];
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function buildInfrastructureMonthlyRows(
        int $storeId,
        string $periodLabel,
        OpenCart4ConfigStorage $configStorage
    ): array {
        $storeKey = (string) $storeId;
        $settings = $this->loadEffectiveSettings($storeKey, $configStorage);

        $periodYear = (int) substr($periodLabel, 0, 4);
        $periodMonth = (int) substr($periodLabel, 5, 2);
        $serviceStartDate = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $periodYear, max(1, $periodMonth))))->format('Y-m-d');

        $rowAssoc = null;
        if (($settings['store_domain'] ?? '') !== '' || ($settings['vkn_tckn'] ?? '') !== '') {
            $rowAssoc = [
                'period_year' => (string) $periodYear,
                'period_month' => (string) $periodMonth,
                'client_vkn_tckn' => (string) ($settings['vkn_tckn'] ?? ''),
                'domain' => (string) ($settings['store_domain'] ?? ''),
                'service_start_date' => $serviceStartDate,
                'status' => !empty($settings['status']) ? 'ACTIVE' : 'PASSIVE',
            ];
        }

        if (Bootstrap::isCoreAvailable() && class_exists(TemplateRegistry::class)) {
            $registry = new TemplateRegistry(null, $configStorage);
            $template = $registry->get('infrastructure_monthly', $storeKey);
            $headers = $template->getHeaders();
            $rows = [];
            if ($rowAssoc !== null) {
                $ordered = [];
                foreach ($template->columns as $col) {
                    $key = (string) ($col['key'] ?? '');
                    $ordered[] = (string) ($rowAssoc[$key] ?? '');
                }
                $rows[] = $ordered;
            }
            return [$headers, $rows];
        }

        $headers = ['DONEM_YIL', 'DONEM_AY', 'HIZMET_ALAN_VKN_TCKN', 'ALAN_ADI', 'HIZMET_BASLANGIC_TARIHI', 'DURUM'];
        $rows = $rowAssoc !== null ? [array_values($rowAssoc)] : [];

        return [$headers, $rows];
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    private function exportToCsv(array $headers, array $rows): string
    {
        if (Bootstrap::isCoreAvailable() && class_exists(CsvExporter::class)) {
            $exporter = new CsvExporter();
            return $exporter->exportRaw($headers, $rows);
        }

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open temporary CSV stream.');
        }

        fputcsv($stream, $headers, ',', '"', '');
        foreach ($rows as $row) {
            $sanitized = array_map(static function ($cell): string {
                $val = (string) $cell;
                if ($val !== '' && in_array($val[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                    return "'" . $val;
                }
                return $val;
            }, $row);
            fputcsv($stream, $sanitized, ',', '"', '');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * @param list<string> $expectedHeaders
     * @return array{valid: bool, errors: list<string>, line_count: int}
     */
    private function validateCsvContent(string $csvContent, array $expectedHeaders): array
    {
        if (Bootstrap::isCoreAvailable() && class_exists(CsvValidator::class) && class_exists(TemplateRegistry::class)) {
            $registry = new TemplateRegistry();
            foreach (['cross_border_annual', 'ahs_monthly_vendors', 'infrastructure_monthly'] as $templateId) {
                try {
                    $tpl = $registry->getBuiltIn($templateId);
                    if ($tpl->getHeaders() === $expectedHeaders) {
                        $validator = new CsvValidator();
                        $res = $validator->validate($csvContent, $tpl);
                        $flatErrors = [];
                        foreach ((array) ($res['errors'] ?? []) as $err) {
                            $flatErrors[] = is_array($err) ? (string) ($err['message'] ?? $err['code'] ?? '') : (string) $err;
                        }
                        return [
                            'valid' => (bool) ($res['valid'] ?? false),
                            'errors' => $flatErrors,
                            'line_count' => (int) ($res['row_count'] ?? 0) + 1,
                        ];
                    }
                } catch (\Throwable) {
                    // Continue checking built-in templates.
                }
            }
        }

        $errors = [];
        $lines = preg_split("/\r\n|\n|\r/", trim($csvContent));
        $lines = is_array($lines) ? array_values(array_filter($lines, static fn (string $line): bool => $line !== '')) : [];

        if ($lines === []) {
            $errors[] = 'CSV icerigi bos olamaz; bos donemlerde en az baslik satiri bulunmalidir.';
            return ['valid' => false, 'errors' => $errors, 'line_count' => 0];
        }

        $headerCols = str_getcsv($lines[0], ',', '"', '');
        if ($headerCols !== $expectedHeaders) {
            $errors[] = 'CSV baslik sutunlari beklenen ETBIS sablonuyla uyusmuyor.';
        }

        $expectedCount = count($expectedHeaders);
        foreach (array_slice($lines, 1) as $idx => $line) {
            $cols = str_getcsv($line, ',', '"', '');
            if (count($cols) !== $expectedCount) {
                $errors[] = sprintf('Satir %d sutun sayisi uyumsuz (%d != %d).', $idx + 2, count($cols), $expectedCount);
            }
            foreach ($cols as $col) {
                if (preg_match('/^\d+,\d{1,2}$/', $col)) {
                    $errors[] = sprintf('Satir %d virgul ondalik ayraci iceriyor ("%s"); nokta (.) kullanilmalidir.', $idx + 2, $col);
                }
            }
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'line_count' => count($lines),
        ];
    }

    /**
     * @param array<string, string> $sources
     * @return list<array<string, string>>
     */
    private function runLegacyQrScanner(array $sources): array
    {
        if (Bootstrap::isCoreAvailable() && class_exists(LegacyQrScanner::class)) {
            $scanner = new LegacyQrScanner();
            $normalized = [];
            foreach ($sources as $source => $content) {
                foreach ($scanner->scanHtml($content, $source) as $finding) {
                    $normalized[] = [
                        'source' => $finding->source . ' (L' . $finding->lineNumber . ')',
                        'pattern' => $finding->type,
                        'snippet' => $finding->matchedSnippet,
                        'severity' => 'warning',
                        'recommendation' => $finding->recommendation,
                    ];
                }
            }
            return $normalized;
        }

        $patterns = [
            'etbis_qr_url' => '/etbis\.eticaret\.gov\.tr/i',
            'etbis_qr_badge_id' => '/id\s*=\s*["\']?ETBIS["\']?/i',
            'etbis_qr_img_or_script' => '/etbis[-_]?qr|karekod.*etbis|etbis.*karekod/i',
            'etbis_site_verification_link' => '/SiteDogrulama|etbis\.ticaret\.gov\.tr\/tr\/Home\/SearchSiteResult/i',
        ];

        $findings = [];
        foreach ($sources as $source => $content) {
            foreach ($patterns as $patternName => $regex) {
                if (preg_match($regex, $content, $match, PREG_OFFSET_CAPTURE)) {
                    $offset = (int) $match[0][1];
                    $start = max(0, $offset - 40);
                    $snippet = trim(substr($content, $start, 140));

                    $findings[] = [
                        'source' => $source,
                        'pattern' => $patternName,
                        'snippet' => $snippet,
                        'severity' => 'warning',
                        'recommendation' => 'ETBIS karekod uygulamasi Agustos/Eylul 2025 tarihinde sonlandirilmistir; bu kalintiyi tema/modul/bilgi sayfasindan kaldirin.',
                    ];
                }
            }
        }

        return $findings;
    }

    /**
     * @return list<array{title: string, due_date: string, role: string, description: string}>
     */
    private function buildComplianceCalendarItems(string $role): array
    {
        if (Bootstrap::isCoreAvailable() && class_exists(ComplianceCalendar::class)) {
            $storeRepo = new OpenCart4StoreRepository($this->db, $this->config, DB_PREFIX);
            $storeId = isset($this->request->get['store_id']) ? max(0, (int) $this->request->get['store_id']) : 0;
            $storeContext = $storeRepo->getStore((string) $storeId);
            if ($storeContext !== null) {
                $calendar = new ComplianceCalendar(null, new OpenCart4ConfigStorage($this->db, DB_PREFIX));
                $reminders = $calendar->buildReminders($storeContext, new \DateTimeImmutable('now'));
                if ($reminders !== []) {
                    $mapped = [];
                    foreach ($reminders as $reminder) {
                        $mapped[] = [
                            'title' => $reminder->title,
                            'due_date' => $reminder->dueAt->format('Y-m-d H:i'),
                            'role' => $storeContext->role,
                            'description' => sprintf('Donem: %s | Durum: %s', $reminder->periodLabel, $reminder->status),
                        ];
                    }
                    return $mapped;
                }
            }
        }

        $year = (int) date('Y');
        $nextMonthEnd = (new \DateTimeImmutable('last day of next month'))->format('Y-m-d');
        $items = [
            [
                'title' => 'Degisiklik Bildirimi (KEP / Odeme / Kargo / Alan Adi)',
                'due_date' => 'Degisiklikten itibaren 30 gun',
                'role' => 'all',
                'description' => 'KEP, alan adi, odeme kurulusu, kargo veya sirket bilgilerindeki degisiklikleri 30 gun icinde e-Devlet/ETBIS uzerinden bildirin.',
            ],
        ];

        if ($role === 'hs_export') {
            $items[] = [
                'title' => 'Yillik Sinir Otesi E-Ihracat Bildirimi (Ulke x Odeme Yontemi)',
                'due_date' => sprintf('%04d-03-31', $year + (date('md') > '0331' ? 1 : 0)),
                'role' => 'hs_export',
                'description' => 'Onceki takvim yilina ait yurt disi satislarin ulke ve odeme yontemi kirilimi her yil 31 Mart tarihine kadar CSV ile yuklenir.',
            ];
        }

        if ($role === 'ahs' || $role === 'infrastructure') {
            $items[] = [
                'title' => 'Aylik Toplu CSV Bildirimi (' . strtoupper($role) . ')',
                'due_date' => $nextMonthEnd,
                'role' => $role,
                'description' => 'Islem bulunmayan aylarda dahi yalnizca baslik satirini iceren tek satirlik CSV ile bildirim yapilir.',
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadEffectiveSettings(string $storeKey, OpenCart4ConfigStorage $configStorage): array
    {
        $saved = $configStorage->getAllSettings($storeKey);
        return array_merge([
            'status' => '1',
            'role' => 'hs',
            'company_title' => (string) ($this->config->get('config_name') ?: ''),
            'vkn_tckn' => '',
            'mersis_no' => '',
            'kep_address' => '',
            'store_domain' => $this->resolveStoreDomain((int) $storeKey),
            'payment_providers' => implode(', ', $this->getActiveExtensions('payment')),
            'cargo_providers' => implode(', ', $this->getActiveExtensions('shipping')),
            'warehouse_addresses' => '',
            'bank_accounts' => '',
            'included_order_statuses' => [],
            'exchange_rate_overrides' => '',
            'update_channel' => 'stable',
            'update_feed_url' => '',
        ], $saved);
    }

    private function resolveStoreDomain(int $storeId): string
    {
        if ($storeId === 0) {
            $url = defined('HTTP_CATALOG') ? (string) HTTP_CATALOG : (string) ($this->config->get('config_url') ?: '');
            $host = parse_url($url, PHP_URL_HOST);
            return is_string($host) ? $host : '';
        }

        $prefix = DB_PREFIX;
        $query = $this->db->query(
            "SELECT `url` FROM `{$prefix}store` WHERE `store_id` = " . (int) $storeId . " LIMIT 1"
        );
        if (!empty($query->row)) {
            $host = parse_url((string) ($query->row['url'] ?? ''), PHP_URL_HOST);
            return is_string($host) ? $host : '';
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function getActiveExtensions(string $type): array
    {
        $prefix = DB_PREFIX;
        $query = $this->db->query(
            "SELECT `code` FROM `{$prefix}extension` WHERE `type` = '" . $this->db->escape($type) . "' ORDER BY `code` ASC"
        );

        $active = [];
        foreach ($query->rows as $row) {
            $code = (string) $row['code'];
            if ($this->config->get($type . '_' . $code . '_status')) {
                $active[] = $code;
            }
        }

        return $active;
    }

    /**
     * @return array<string, float>
     */
    private function parseRateOverrides(string $raw): array
    {
        $overrides = [];
        $lines = preg_split("/\r\n|\n|\r/", trim($raw));
        if (!is_array($lines)) {
            return [];
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, '=')) {
                continue;
            }
            [$code, $val] = explode('=', $line, 2);
            $rate = (float) str_replace(',', '.', trim($val));
            if ($rate > 0.0) {
                $overrides[strtoupper(trim($code))] = $rate;
            }
        }

        return $overrides;
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: string}
     */
    private function resolveMonthBounds(string $month): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = date('Y-m', strtotime('first day of last month'));
        }
        $from = new \DateTimeImmutable($month . '-01 00:00:00');
        $to = $from->modify('last day of this month')->setTime(23, 59, 59);
        return [$from, $to, $month];
    }

    private function stringifyValue(mixed $value): string
    {
        if (is_array($value)) {
            return implode(', ', array_map('strval', $value));
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return trim((string) $value);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function outputJson(array $payload): void
    {
        $this->response->addHeader('Content-Type: application/json; charset=utf-8');
        $this->response->setOutput((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
