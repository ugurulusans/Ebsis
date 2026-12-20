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
 * - Zero fatal error if `ebsis-core` is missing: displays a clear Turkish reinstall notice in admin UI.
 * - Dynamic OC 4.0.2+ (`.`) vs OC 4.0.0-4.0.1 (`|`) route action separator via `Bootstrap::actionRoute()`.
 * - Preserves custom CSV delimiter (`;`, `,`, etc.) and supports e-Devlet empty CSV template header import.
 * - Tracks KEP, domain, payment, cargo, database country, infrastructure, mobile apps, and company changes (30-day rule).
 */
class EbsisCompliance extends \Opencart\System\Engine\Controller
{
    private const ROUTE_BASE = 'extension/ebsis_compliance/module/ebsis_compliance';
    private const EVENT_CODE_MENU = 'ebsis_compliance_menu';
    private const EVENT_CODE_SETTINGS = 'ebsis_compliance_setting_watch';
    private const SUPPORTED_ROLES = ['hs', 'hs_export', 'ahs', 'infrastructure'];
    private const ALLOWED_TEMPLATE_IDS = ['cross_border_annual', 'ahs_monthly_vendors', 'infrastructure_monthly'];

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
        $userToken = (string) ($this->session->data['user_token'] ?? '');

        $data = [
            'heading_title' => $this->language->get('heading_title'),
            'user_token' => $userToken,
            'store_id' => $storeId,
            'core_available' => Bootstrap::isCoreAvailable(),
            'core_error' => Bootstrap::getCoreLoadError() ?: $this->language->get('text_core_missing_body'),
            'core_diagnostics' => Bootstrap::getCoreLoadDiagnostics(),
            'core_version' => Bootstrap::getCoreVersion(),
            'module_version' => Bootstrap::MODULE_VERSION,
            'platform_version' => defined('VERSION') ? (string) VERSION : '4.0.2+',
            'route_separator' => Bootstrap::routeSeparator(),
            'php_version' => PHP_VERSION,
            'breadcrumbs' => [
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
            ],
            'save' => $this->url->link(Bootstrap::actionRoute('save'), 'user_token=' . $userToken . '&store_id=' . $storeId),
            'back' => $this->url->link('marketplace/extension', 'user_token=' . $userToken . '&type=module'),
            'store_switch_base_url' => $this->url->link(self::ROUTE_BASE, 'user_token=' . $userToken),
        ];

        // Guard: NEVER instantiate core-contract adapters when ebsis-core is missing (prevents PHP Fatal Error).
        if (!Bootstrap::isCoreAvailable()) {
            $data['stores'] = [];
            $data['settings'] = [];
            $data['roles'] = [];
            $data['order_statuses'] = [];
            $data['change_events'] = [];
            $data['pending_alert_count'] = 0;
            $data['snapshots'] = [];
            $data['archives'] = [];
            $data['pending_migrations'] = [];
            $data['migration_history'] = [];
            $data['calendar_items'] = [];
            $data['custom_templates'] = [];
            $data['compliance_checklist'] = [];
            $data['report_year'] = (int) date('Y') - 1;
            $data['report_month'] = date('Y-m', strtotime('first day of last month'));
            $data['url_generate_report'] = '';
            $data['url_download_csv'] = '';
            $data['url_acknowledge_alert'] = '';
            $data['url_scan_legacy_qr'] = '';
            $data['url_check_update'] = '';
            $data['url_upgrade'] = '';
            $data['url_import_template'] = '';
            $data['header'] = $this->load->controller('common/header');
            $data['column_left'] = $this->load->controller('common/column_left');
            $data['footer'] = $this->load->controller('common/footer');

            $this->response->setOutput($this->load->view(self::ROUTE_BASE, $data));
            return;
        }

        $configStorage = new OpenCart4ConfigStorage($this->db, DB_PREFIX);
        $storeRepo = new OpenCart4StoreRepository($this->db, $this->config, DB_PREFIX);
        $settings = $this->loadEffectiveSettings($storeKey, $configStorage);

        $data['stores'] = $storeRepo->getStoresAsArray();
        $data['settings'] = $settings;
        $data['roles'] = [
            'hs' => $this->language->get('role_hs'),
            'hs_export' => $this->language->get('role_hs_export'),
            'ahs' => $this->language->get('role_ahs'),
            'infrastructure' => $this->language->get('role_infrastructure'),
        ];

        $data['url_generate_report'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('generateReport'), 'user_token=' . $userToken . '&store_id=' . $storeId));
        $data['url_download_csv'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('downloadCsv'), 'user_token=' . $userToken . '&store_id=' . $storeId));
        $data['url_acknowledge_alert'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('acknowledgeAlert'), 'user_token=' . $userToken . '&store_id=' . $storeId));
        $data['url_scan_legacy_qr'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('scanLegacyQr'), 'user_token=' . $userToken . '&store_id=' . $storeId));
        $data['url_check_update'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('checkUpdate'), 'user_token=' . $userToken . '&store_id=' . $storeId));
        $data['url_upgrade'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('upgrade'), 'user_token=' . $userToken . '&store_id=' . $storeId));
        $data['url_import_template'] = str_replace('&amp;', '&', $this->url->link(Bootstrap::actionRoute('importCustomCsvHeader'), 'user_token=' . $userToken . '&store_id=' . $storeId));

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
        $data['custom_templates'] = $this->loadTemplateSummaries($storeKey, $configStorage);
        $data['compliance_checklist'] = $this->buildComplianceChecklist($settings, $data['pending_alert_count'], count($data['snapshots']));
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

        if (!Bootstrap::isCoreAvailable()) {
            $this->outputJson(['error' => Bootstrap::getCoreLoadError() ?: $this->language->get('text_core_missing_body')]);
            return;
        }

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

        if (!Bootstrap::isCoreAvailable()) {
            $this->outputJson(['error' => Bootstrap::getCoreLoadError() ?: $this->language->get('text_core_missing_body')]);
            return;
        }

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
            $vendorProvider = new OpenCart4VendorProvider($this->db, DB_PREFIX, $configStorage, $exchangeProvider, $this->config);

            if ($reportType === 'hs_export_annual') {
                $from = new \DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year));
                $to = new \DateTimeImmutable(sprintf('%04d-12-31 23:59:59', $year));
                $periodLabel = (string) $year;
                $filename = sprintf('etbis-e-ihracat-store%d-%04d.csv', $storeId, $year);
                [$headers, $rows, $delimiter, $includeBom, $templateId] = $this->buildCrossBorderMatrix(
                    $storeKey,
                    $from,
                    $to,
                    $orderProvider,
                    $exchangeProvider,
                    $configStorage
                );
            } elseif ($reportType === 'ahs_monthly') {
                [$from, $to, $periodLabel] = $this->resolveMonthBounds($month);
                $filename = sprintf('etbis-ahs-store%d-%s.csv', $storeId, $periodLabel);
                [$headers, $rows, $delimiter, $includeBom, $templateId] = $this->buildAhsMonthlyRows(
                    $storeKey,
                    $from,
                    $to,
                    $vendorProvider,
                    $configStorage
                );
            } else {
                [$from, $to, $periodLabel] = $this->resolveMonthBounds($month);
                $filename = sprintf('etbis-altyapi-store%d-%s.csv', $storeId, $periodLabel);
                [$headers, $rows, $delimiter, $includeBom, $templateId] = $this->buildInfrastructureMonthlyRows(
                    $storeId,
                    $periodLabel,
                    $configStorage
                );
            }

            $csvContent = $this->exportToCsv($headers, $rows, $delimiter, $includeBom);
            $validation = $this->validateCsvContent($csvContent, $headers, $delimiter, $templateId, $storeKey, $configStorage);
            $dataWarnings = array_values(array_unique(array_merge(
                $orderProvider->getWarnings(),
                $vendorProvider->getWarnings()
            )));

            $archiveId = $this->model_extension_ebsis_compliance_module_ebsis_compliance->saveArchive($storeId, [
                'report_type' => $reportType,
                'period_label' => $periodLabel,
                'filename' => $filename,
                'row_count' => count($rows),
                'csv_content' => $csvContent,
                'validation_status' => $validation['valid'] ? 'valid' : 'invalid',
                'validation_notes' => implode('; ', array_merge($validation['errors'], $dataWarnings)),
            ]);

            $this->outputJson([
                'success' => true,
                'archive_id' => $archiveId,
                'filename' => $filename,
                'period_label' => $periodLabel,
                'delimiter' => $delimiter,
                'row_count' => count($rows),
                'headers' => $headers,
                'preview_rows' => array_slice($rows, 0, 25),
                'validation' => $validation,
                'warnings' => $dataWarnings,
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

    /**
     * Imports a user-supplied empty e-Devlet CSV header file/snippet into TemplateRegistry
     * (or resets to the built-in template) with automatic delimiter detection and column mapping.
     */
    public function importCustomCsvHeader(): void
    {
        $this->load->language(self::ROUTE_BASE);

        if (!Bootstrap::isCoreAvailable()) {
            $this->outputJson(['error' => Bootstrap::getCoreLoadError() ?: $this->language->get('text_core_missing_body')]);
            return;
        }

        if (!$this->user->hasPermission('modify', self::ROUTE_BASE)) {
            $this->outputJson(['error' => $this->language->get('error_permission')]);
            return;
        }

        $storeId = isset($this->request->get['store_id']) ? max(0, (int) $this->request->get['store_id']) : 0;
        $templateId = trim((string) ($this->request->post['template_id'] ?? ''));
        if (!in_array($templateId, self::ALLOWED_TEMPLATE_IDS, true)) {
            $this->outputJson(['error' => $this->language->get('error_invalid_template')]);
            return;
        }

        $scope = (string) ($this->request->post['scope'] ?? 'store');
        $scopeKey = $scope === 'global' ? null : (string) $storeId;
        $mode = (string) ($this->request->post['action_mode'] ?? 'import');

        try {
            $configStorage = new OpenCart4ConfigStorage($this->db, DB_PREFIX);
            $registry = new TemplateRegistry(null, $configStorage);

            if ($mode === 'clear') {
                $registry->clearCustomOverride($templateId, $scopeKey);
                $reset = $registry->get($templateId, (string) $storeId);
                $this->outputJson([
                    'success' => true,
                    'message' => $this->language->get('text_template_reset_success'),
                    'template_id' => $reset->templateId,
                    'schema_version' => $reset->schemaVersion,
                    'delimiter' => $reset->delimiter,
                    'headers' => $reset->getHeaders(),
                    'is_custom_override' => $reset->isCustomOverride,
                ]);
                return;
            }

            $sampleCsv = '';
            $uploaded = $this->request->files['template_file'] ?? ($_FILES['template_file'] ?? null);
            if (is_array($uploaded) && !empty($uploaded['tmp_name']) && (int) ($uploaded['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo((string) ($uploaded['name'] ?? ''), PATHINFO_EXTENSION));
                if ($ext !== 'csv') {
                    $this->outputJson(['error' => $this->language->get('error_template_csv_only')]);
                    return;
                }
                if ((int) ($uploaded['size'] ?? 0) > 524288) {
                    $this->outputJson(['error' => $this->language->get('error_template_too_large')]);
                    return;
                }
                $sampleCsv = (string) file_get_contents((string) $uploaded['tmp_name']);
            } else {
                $sampleCsv = trim((string) ($this->request->post['sample_csv'] ?? ''));
            }

            if ($sampleCsv === '') {
                $this->outputJson(['error' => $this->language->get('error_template_empty')]);
                return;
            }

            $columnKeyOverrides = [];
            $rawOverrides = $this->request->post['column_key_overrides'] ?? '';
            if (is_string($rawOverrides) && trim($rawOverrides) !== '') {
                $decoded = json_decode($rawOverrides, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $idx => $key) {
                        $trimmedKey = trim((string) $key);
                        if ($trimmedKey !== '') {
                            $columnKeyOverrides[(int) $idx] = $trimmedKey;
                        }
                    }
                }
            } elseif (is_array($rawOverrides)) {
                foreach ($rawOverrides as $idx => $key) {
                    $trimmedKey = trim((string) $key);
                    if ($trimmedKey !== '') {
                        $columnKeyOverrides[(int) $idx] = $trimmedKey;
                    }
                }
            }

            $definition = $registry->importCustomCsvHeader(
                $templateId,
                $sampleCsv,
                $scopeKey,
                null,
                $columnKeyOverrides
            );

            $this->outputJson([
                'success' => true,
                'message' => $this->language->get('text_template_import_success'),
                'template_id' => $definition->templateId,
                'schema_version' => $definition->schemaVersion,
                'delimiter' => $definition->delimiter,
                'headers' => $definition->getHeaders(),
                'columns' => $definition->columns,
                'is_custom_override' => $definition->isCustomOverride,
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

        if (!Bootstrap::isCoreAvailable()) {
            $this->outputJson(['error' => Bootstrap::getCoreLoadError() ?: $this->language->get('text_core_missing_body')]);
            return;
        }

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
        if (!Bootstrap::isCoreAvailable()) {
            return;
        }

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

        $includedStatuses = $this->sanitizeIntList($this->request->post['included_order_statuses'] ?? []);
        $cancelledStatuses = $this->sanitizeIntList($this->request->post['cancelled_order_statuses'] ?? []);
        $refundedStatuses = $this->sanitizeIntList($this->request->post['refunded_order_statuses'] ?? []);

        $dbCountry = strtoupper(trim((string) ($this->request->post['database_country'] ?? 'TR')));
        if (preg_match('/^[A-Z]{2}$/', $dbCountry) !== 1) {
            $dbCountry = 'TR';
        }

        $fields = [
            'status' => !empty($this->request->post['status']) ? '1' : '0',
            'role' => $role,
            'company_title' => trim((string) ($this->request->post['company_title'] ?? '')),
            'vkn_tckn' => trim((string) ($this->request->post['vkn_tckn'] ?? '')),
            'mersis_no' => trim((string) ($this->request->post['mersis_no'] ?? '')),
            'kep_address' => trim((string) ($this->request->post['kep_address'] ?? '')),
            'store_domain' => trim((string) ($this->request->post['store_domain'] ?? '')),
            'database_country' => $dbCountry,
            'infrastructure_provider' => trim((string) ($this->request->post['infrastructure_provider'] ?? 'OpenCart (Self-Hosted)')),
            'mobile_apps' => trim((string) ($this->request->post['mobile_apps'] ?? '')),
            'payment_providers' => trim((string) ($this->request->post['payment_providers'] ?? '')),
            'cargo_providers' => trim((string) ($this->request->post['cargo_providers'] ?? '')),
            'warehouse_addresses' => trim((string) ($this->request->post['warehouse_addresses'] ?? '')),
            'bank_accounts' => trim((string) ($this->request->post['bank_accounts'] ?? '')),
            'included_order_statuses' => $includedStatuses,
            'cancelled_order_statuses' => $cancelledStatuses,
            'refunded_order_statuses' => $refundedStatuses,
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
            'database_country' => strtoupper(trim((string) ($settings['database_country'] ?? 'TR'))),
            'infrastructure_provider' => trim((string) ($settings['infrastructure_provider'] ?? 'OpenCart (Self-Hosted)')),
            'mobile_apps' => trim((string) ($settings['mobile_apps'] ?? '')),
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
        $previousPayload = $previousRow !== null
            ? (json_decode((string) ($previousRow['payload_json'] ?? '{}'), true) ?: [])
            : null;

        if (Bootstrap::isCoreAvailable() && class_exists(ConfigSnapshot::class)) {
            $paymentList = array_values(array_unique(array_filter(array_map('trim', array_merge(
                explode(',', (string) ($newPayload['payment_providers'] ?? '')),
                (array) ($newPayload['active_payment_extensions'] ?? [])
            )))));
            $carrierList = array_values(array_unique(array_filter(array_map('trim', array_merge(
                explode(',', (string) ($newPayload['cargo_providers'] ?? '')),
                (array) ($newPayload['active_shipping_extensions'] ?? [])
            )))));
            $mobileAppsList = array_values(array_unique(array_filter(array_map(
                'trim',
                preg_split('/[\r\n,]+/', (string) ($newPayload['mobile_apps'] ?? '')) ?: []
            ))));
            $databaseCountry = strtoupper(trim((string) ($newPayload['database_country'] ?? 'TR')));
            $infrastructureProvider = trim((string) ($newPayload['infrastructure_provider'] ?? ''));

            $newSnapshot = $this->buildCoreConfigSnapshot(
                storeKey: (string) $storeId,
                domain: (string) ($newPayload['store_domain'] ?? ''),
                vknTckn: (string) ($newPayload['vkn_tckn'] ?? ''),
                mersis: (string) ($newPayload['mersis_no'] ?? ''),
                kep: (string) ($newPayload['kep_address'] ?? ''),
                role: $role,
                paymentProviders: $paymentList,
                carriers: $carrierList,
                infrastructureProvider: $infrastructureProvider,
                mobileApps: $mobileAppsList,
                databaseCountry: $databaseCountry,
                extra: [
                    'created_by' => $actor,
                    'database_country' => $databaseCountry,
                    'company_title' => (string) ($newPayload['company_title'] ?? ''),
                    'warehouse_addresses' => (string) ($newPayload['warehouse_addresses'] ?? ''),
                    'bank_accounts' => (string) ($newPayload['bank_accounts'] ?? ''),
                ]
            );

            $previousSnapshot = $configStorage->getLatestSnapshot((string) $storeId);
            if ($previousSnapshot !== null && $previousSnapshot->getFingerprint() === $newSnapshot->getFingerprint()) {
                return;
            }

            $configStorage->saveSnapshot($newSnapshot);

            if ($previousSnapshot !== null && class_exists(ChangeDetector::class)) {
                $detector = new ChangeDetector($configStorage, 30);
                $events = $detector->detectChanges($previousSnapshot, $newSnapshot);
                $recordedFields = [];
                foreach ($events as $ev) {
                    $recordedFields[$ev->field] = true;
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

                $oldDbCountry = strtoupper(trim((string) ($previousSnapshot->extra['database_country'] ?? '')));
                if (!isset($recordedFields['database_country']) && $oldDbCountry !== '' && $oldDbCountry !== $databaseCountry) {
                    $this->model_extension_ebsis_compliance_module_ebsis_compliance->recordChangeEvent($storeId, [
                        'field_key' => 'database_country',
                        'category' => 'infrastructure',
                        'old_value' => $oldDbCountry,
                        'new_value' => $databaseCountry,
                        'severity' => 'warning',
                        'note' => 'Veritabanı barındırma ülkesi değişti; 30 gün içinde ETBİS üzerinden güncelleyin.',
                    ]);
                }
                return;
            }
        }

        $newJson = (string) json_encode($newPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $newHash = hash('sha256', $newJson);
        if ($previousRow !== null && (string) ($previousRow['snapshot_hash'] ?? '') === $newHash) {
            return;
        }
        $this->model_extension_ebsis_compliance_module_ebsis_compliance->saveSnapshotRow($storeId, $role, $newPayload, $actor);

        if (is_array($previousPayload)) {
            $trackedFields = [
                'kep_address' => 'kep',
                'store_domain' => 'domain',
                'database_country' => 'infrastructure',
                'infrastructure_provider' => 'infrastructure',
                'mobile_apps' => 'mobile_apps',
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
                        'note' => '30 gün içinde e-Devlet / ETBİS üzerinden bildiriniz.',
                    ]);
                }
            }
        }
    }

    /**
     * @param list<string> $paymentProviders
     * @param list<string> $carriers
     * @param list<string> $mobileApps
     * @param array<string, mixed> $extra
     */
    private function buildCoreConfigSnapshot(
        string $storeKey,
        string $domain,
        string $vknTckn,
        string $mersis,
        string $kep,
        string $role,
        array $paymentProviders,
        array $carriers,
        string $infrastructureProvider,
        array $mobileApps,
        string $databaseCountry,
        array $extra
    ): ConfigSnapshot {
        $capturedAt = new \DateTimeImmutable('now');
        $params = [
            'storeKey' => $storeKey,
            'capturedAt' => $capturedAt,
            'domain' => $domain,
            'vknTckn' => $vknTckn,
            'mersis' => $mersis,
            'kep' => $kep,
            'role' => $role,
            'paymentProviders' => $paymentProviders,
            'carriers' => $carriers,
            'infrastructureProvider' => $infrastructureProvider,
            'mobileApps' => $mobileApps,
            'extra' => $extra,
        ];

        $ctor = (new \ReflectionClass(ConfigSnapshot::class))->getConstructor();
        if ($ctor !== null) {
            foreach ($ctor->getParameters() as $param) {
                if ($param->getName() === 'databaseCountry') {
                    $params['databaseCountry'] = $databaseCountry;
                    break;
                }
            }
        }

        /** @var ConfigSnapshot $snapshot */
        $snapshot = Bootstrap::hydrateModel(ConfigSnapshot::class, $params);
        return $snapshot;
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>, 2: string, 3: bool, 4: string}
     */
    private function buildCrossBorderMatrix(
        string $storeKey,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        OpenCart4OrderProvider $orderProvider,
        OpenCart4ExchangeRateProvider $exchangeProvider,
        OpenCart4ConfigStorage $configStorage
    ): array {
        $templateId = 'cross_border_annual';
        $delimiter = ',';
        $includeBom = false;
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
                    $registry = new TemplateRegistry(null, $configStorage);
                    $template = $registry->get($templateId, $storeKey);
                    $headers = $template->getHeaders();
                    $delimiter = $template->delimiter;
                    $includeBom = $template->includeBom;
                    $orderedRows = [];
                    foreach ($templateRows as $rowAssoc) {
                        $ordered = [];
                        foreach ($template->columns as $col) {
                            $key = (string) ($col['key'] ?? '');
                            $ordered[] = (string) ($rowAssoc[$key] ?? '');
                        }
                        $orderedRows[] = $ordered;
                    }
                    return [$headers, $orderedRows, $delimiter, $includeBom, $templateId];
                }
            }
        }

        $rawOrders = $orderProvider->fetchRawOrders($storeKey, $from, $to);
        $matrix = [];

        foreach ($rawOrders as $order) {
            if (empty($order['is_cross_border'])) {
                continue;
            }
            if (($order['status'] ?? '') === 'cancelled' || ($order['status'] ?? '') === 'refunded') {
                continue;
            }
            if ((float) ($order['amount_try'] ?? 0.0) <= 0.0) {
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

        return [$headers, $rows, $delimiter, $includeBom, $templateId];
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>, 2: string, 3: bool, 4: string}
     */
    private function buildAhsMonthlyRows(
        string $storeKey,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        OpenCart4VendorProvider $vendorProvider,
        OpenCart4ConfigStorage $configStorage
    ): array {
        $templateId = 'ahs_monthly_vendors';
        $delimiter = ',';
        $includeBom = false;
        $headers = ['DONEM_YIL', 'DONEM_AY', 'VKN_TCKN', 'MERSIS_NO', 'TICARET_UNVANI', 'IL_KODU', 'KATEGORI_KODU', 'BRUT_HACIM_TRY', 'SIPARIS_ADEDI'];

        if (Bootstrap::isCoreAvailable() && class_exists(TemplateRegistry::class)) {
            $registry = new TemplateRegistry(null, $configStorage);
            $template = $registry->get($templateId, $storeKey);
            $headers = $template->getHeaders();
            $delimiter = $template->delimiter;
            $includeBom = $template->includeBom;
            $vendorRecords = $vendorProvider->getVendors($storeKey, $from, $to);
            $rows = [];
            foreach ($vendorRecords as $record) {
                $assoc = $record->toTemplateRow();
                if (trim($record->provinceCode) === '') {
                    $assoc['province_code'] = '';
                }
                $ordered = [];
                foreach ($template->columns as $col) {
                    $key = (string) ($col['key'] ?? '');
                    $ordered[] = (string) ($assoc[$key] ?? '');
                }
                $rows[] = $ordered;
            }
            return [$headers, $rows, $delimiter, $includeBom, $templateId];
        }

        $vendors = $vendorProvider->fetchRawVendorSummaries($storeKey, $from, $to);
        $rows = [];
        foreach ($vendors as $v) {
            $rows[] = [
                $from->format('Y'),
                (string) (int) $from->format('m'),
                (string) ($v['vkn_tckn'] ?? ''),
                (string) ($v['mersis_no'] ?? ''),
                (string) ($v['trade_name'] ?? ''),
                (string) ($v['province_code'] ?? ''),
                (string) ($v['category_code'] ?? ''),
                number_format((float) ($v['gross_volume_try'] ?? 0.0), 2, '.', ''),
                (string) ($v['order_count'] ?? 0),
            ];
        }

        return [$headers, $rows, $delimiter, $includeBom, $templateId];
    }

    /**
     * @return array{0: list<string>, 1: list<list<string>>, 2: string, 3: bool, 4: string}
     */
    private function buildInfrastructureMonthlyRows(
        int $storeId,
        string $periodLabel,
        OpenCart4ConfigStorage $configStorage
    ): array {
        $templateId = 'infrastructure_monthly';
        $delimiter = ',';
        $includeBom = false;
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
            $template = $registry->get($templateId, $storeKey);
            $headers = $template->getHeaders();
            $delimiter = $template->delimiter;
            $includeBom = $template->includeBom;
            $rows = [];
            if ($rowAssoc !== null) {
                $ordered = [];
                foreach ($template->columns as $col) {
                    $key = (string) ($col['key'] ?? '');
                    $ordered[] = (string) ($rowAssoc[$key] ?? '');
                }
                $rows[] = $ordered;
            }
            return [$headers, $rows, $delimiter, $includeBom, $templateId];
        }

        $headers = ['DONEM_YIL', 'DONEM_AY', 'HIZMET_ALAN_VKN_TCKN', 'ALAN_ADI', 'HIZMET_BASLANGIC_TARIHI', 'DURUM'];
        $rows = $rowAssoc !== null ? [array_values($rowAssoc)] : [];

        return [$headers, $rows, $delimiter, $includeBom, $templateId];
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    private function exportToCsv(array $headers, array $rows, string $delimiter = ',', bool $includeBom = false): string
    {
        if (Bootstrap::isCoreAvailable() && class_exists(CsvExporter::class)) {
            $exporter = new CsvExporter();
            return $exporter->exportRaw($headers, $rows, $delimiter, $includeBom);
        }

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open temporary CSV stream.');
        }

        fputcsv($stream, $headers, $delimiter, '"', '');
        foreach ($rows as $row) {
            $sanitized = array_map(static function ($cell): string {
                $val = (string) $cell;
                if ($val !== '' && in_array($val[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                    return "'" . $val;
                }
                return $val;
            }, $row);
            fputcsv($stream, $sanitized, $delimiter, '"', '');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $includeBom ? ("\xEF\xBB\xBF" . $csv) : $csv;
    }

    /**
     * @param list<string> $expectedHeaders
     * @return array{valid: bool, errors: list<string>, warnings: list<string>, line_count: int}
     */
    private function validateCsvContent(
        string $csvContent,
        array $expectedHeaders,
        string $delimiter = ',',
        string $templateId = '',
        string $storeKey = '0',
        ?OpenCart4ConfigStorage $configStorage = null
    ): array {
        if (Bootstrap::isCoreAvailable() && class_exists(CsvValidator::class) && class_exists(TemplateRegistry::class)) {
            $registry = new TemplateRegistry(null, $configStorage);
            $candidates = $templateId !== '' ? [$templateId] : self::ALLOWED_TEMPLATE_IDS;
            foreach ($candidates as $tid) {
                try {
                    $tpl = $registry->get($tid, $storeKey);
                    if ($tpl->getHeaders() === $expectedHeaders) {
                        $validator = new CsvValidator();
                        $res = $validator->validate($csvContent, $tpl, $delimiter);
                        $flatErrors = [];
                        foreach ((array) ($res['errors'] ?? []) as $err) {
                            $flatErrors[] = is_array($err) ? (string) ($err['message'] ?? $err['code'] ?? '') : (string) $err;
                        }
                        $flatWarnings = [];
                        foreach ((array) ($res['warnings'] ?? []) as $warn) {
                            $flatWarnings[] = is_array($warn) ? (string) ($warn['message'] ?? $warn['code'] ?? '') : (string) $warn;
                        }
                        return [
                            'valid' => (bool) ($res['valid'] ?? false),
                            'errors' => $flatErrors,
                            'warnings' => $flatWarnings,
                            'line_count' => (int) ($res['row_count'] ?? 0) + 1,
                        ];
                    }
                } catch (\Throwable) {
                    // Continue checking templates.
                }
            }
        }

        $errors = [];
        $lines = preg_split("/\r\n|\n|\r/", trim($csvContent));
        $lines = is_array($lines) ? array_values(array_filter($lines, static fn (string $line): bool => $line !== '')) : [];

        if ($lines === []) {
            $errors[] = 'CSV icerigi bos olamaz; bos donemlerde en az baslik satiri bulunmalidir.';
            return ['valid' => false, 'errors' => $errors, 'warnings' => [], 'line_count' => 0];
        }

        $headerCols = str_getcsv($lines[0], $delimiter, '"', '');
        if ($headerCols !== $expectedHeaders) {
            $errors[] = 'CSV baslik sutunlari beklenen ETBIS sablonuyla uyusmuyor.';
        }

        $expectedCount = count($expectedHeaders);
        foreach (array_slice($lines, 1) as $idx => $line) {
            $cols = str_getcsv($line, $delimiter, '"', '');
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
            'warnings' => [],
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
                            'description' => sprintf('Dönem: %s | Durum: %s', $reminder->periodLabel, $reminder->status),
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
                'title' => 'Değişiklik Bildirimi (KEP / Ödeme / Kargo / Alan Adı)',
                'due_date' => 'Değişiklikten itibaren 30 gün',
                'role' => 'all',
                'description' => 'KEP, alan adı, ödeme kuruluşu, kargo, veritabanı ülkesi veya şirket bilgilerindeki değişiklikleri 30 gün içinde e-Devlet/ETBİS üzerinden bildirin.',
            ],
        ];

        if ($role === 'hs_export') {
            $items[] = [
                'title' => 'Yıllık Sınır Ötesi E-İhracat Bildirimi (Ülke × Ödeme Yöntemi)',
                'due_date' => sprintf('%04d-03-31', $year + (date('md') > '0331' ? 1 : 0)),
                'role' => 'hs_export',
                'description' => 'Önceki takvim yılına ait yurt dışı satışların ülke ve ödeme yöntemi kırılımı her yıl 31 Mart tarihine kadar CSV ile yüklenir.',
            ];
        }

        if ($role === 'ahs' || $role === 'infrastructure') {
            $items[] = [
                'title' => 'Aylık Toplu CSV Bildirimi (' . strtoupper($role) . ')',
                'due_date' => $nextMonthEnd,
                'role' => $role,
                'description' => 'İşlem bulunmayan aylarda dahi yalnızca başlık satırını içeren tek satırlık CSV ile bildirim yapılır.',
            ];
        }

        return $items;
    }

    /**
     * @return list<array{template_id: string, schema_version: string, delimiter: string, is_custom: bool, headers: list<string>}>
     */
    private function loadTemplateSummaries(string $storeKey, OpenCart4ConfigStorage $configStorage): array
    {
        if (!Bootstrap::isCoreAvailable() || !class_exists(TemplateRegistry::class)) {
            return [];
        }

        $registry = new TemplateRegistry(null, $configStorage);
        $list = [];
        foreach (self::ALLOWED_TEMPLATE_IDS as $tid) {
            try {
                $def = $registry->get($tid, $storeKey);
                $list[] = [
                    'template_id' => $def->templateId,
                    'schema_version' => $def->schemaVersion,
                    'delimiter' => $def->delimiter,
                    'is_custom' => $def->isCustomOverride,
                    'headers' => $def->getHeaders(),
                ];
            } catch (\Throwable) {
                // Skip unreadable template
            }
        }
        return $list;
    }

    /**
     * @param array<string, mixed> $settings
     * @return list<array{key: string, label: string, status: string, detail: string}>
     */
    private function buildComplianceChecklist(array $settings, int $pendingAlerts, int $snapshotCount): array
    {
        $hasIdentity = trim((string) ($settings['vkn_tckn'] ?? '')) !== ''
            && trim((string) ($settings['kep_address'] ?? '')) !== ''
            && trim((string) ($settings['store_domain'] ?? '')) !== '';
        $hasInfra = trim((string) ($settings['database_country'] ?? '')) !== ''
            && trim((string) ($settings['infrastructure_provider'] ?? '')) !== '';
        $hasProviders = trim((string) ($settings['payment_providers'] ?? '')) !== ''
            || trim((string) ($settings['cargo_providers'] ?? '')) !== '';

        return [
            [
                'key' => 'identity',
                'label' => $this->language->get('checklist_identity'),
                'status' => $hasIdentity ? 'ok' : 'warn',
                'detail' => $hasIdentity
                    ? $this->language->get('checklist_identity_ok')
                    : $this->language->get('checklist_identity_missing'),
            ],
            [
                'key' => 'infra',
                'label' => $this->language->get('checklist_infra'),
                'status' => $hasInfra ? 'ok' : 'warn',
                'detail' => sprintf(
                    '%s / %s',
                    (string) ($settings['database_country'] ?? 'TR'),
                    (string) ($settings['infrastructure_provider'] ?? 'OpenCart')
                ),
            ],
            [
                'key' => 'providers',
                'label' => $this->language->get('checklist_providers'),
                'status' => $hasProviders ? 'ok' : 'warn',
                'detail' => $hasProviders
                    ? $this->language->get('checklist_providers_ok')
                    : $this->language->get('checklist_providers_missing'),
            ],
            [
                'key' => 'alerts',
                'label' => $this->language->get('checklist_alerts'),
                'status' => $pendingAlerts === 0 ? 'ok' : 'danger',
                'detail' => $pendingAlerts === 0
                    ? $this->language->get('checklist_alerts_ok')
                    : sprintf($this->language->get('checklist_alerts_pending'), $pendingAlerts),
            ],
            [
                'key' => 'snapshot',
                'label' => $this->language->get('checklist_snapshot'),
                'status' => $snapshotCount > 0 ? 'ok' : 'warn',
                'detail' => $snapshotCount > 0
                    ? sprintf($this->language->get('checklist_snapshot_ok'), $snapshotCount)
                    : $this->language->get('checklist_snapshot_missing'),
            ],
        ];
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
            'database_country' => $this->resolveStoreCountryIso2((int) $storeKey),
            'infrastructure_provider' => 'OpenCart (Self-Hosted)',
            'mobile_apps' => '',
            'payment_providers' => implode(', ', $this->getActiveExtensions('payment')),
            'cargo_providers' => implode(', ', $this->getActiveExtensions('shipping')),
            'warehouse_addresses' => '',
            'bank_accounts' => '',
            'included_order_statuses' => [],
            'cancelled_order_statuses' => [],
            'refunded_order_statuses' => [],
            'exchange_rate_overrides' => '',
            'update_channel' => 'stable',
            'update_feed_url' => '',
        ], $saved);
    }

    private function resolveStoreCountryIso2(int $storeId): string
    {
        $prefix = DB_PREFIX;
        $countryId = 0;
        $q = $this->db->query(
            "SELECT `value` FROM `{$prefix}setting`
             WHERE `store_id` = " . (int) $storeId . " AND `code` = 'config' AND `key` = 'config_country_id'
             LIMIT 1"
        );
        if (!empty($q->row['value'])) {
            $countryId = (int) $q->row['value'];
        } else {
            $countryId = (int) ($this->config->get('config_country_id') ?: 0);
        }

        if ($countryId > 0) {
            $cq = $this->db->query("SELECT `iso_code_2` FROM `{$prefix}country` WHERE `country_id` = " . (int) $countryId . " LIMIT 1");
            $iso2 = strtoupper(trim((string) ($cq->row['iso_code_2'] ?? '')));
            if (preg_match('/^[A-Z]{2}$/', $iso2) === 1) {
                return $iso2;
            }
        }

        return 'TR';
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
     * @return list<int>
     */
    private function sanitizeIntList(mixed $input): array
    {
        if (!is_array($input)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('intval', $input), static fn (int $id): bool => $id > 0)));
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
