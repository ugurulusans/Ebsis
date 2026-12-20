<?php
/**
 * Legacy ModuleAdminController for PrestaShop 8.x and 9.x.
 *
 * Symfony bridge note:
 * PS 8/9 can host a Symfony admin route that injects Ebsis\PrestaShop\Service\ComplianceManager
 * from config/services.xml. This controller stays on the legacy stack so the same dashboard,
 * CSV export/validate, QR scan and update-check actions work on both major versions without
 * requiring a migrated BO route. A future Symfony controller should call the same manager
 * methods and must not introduce an ETBİS HTTP API client.
 */
declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__DIR__, 2) . '/autoload.php';

use Ebsis\PrestaShop\Service\ComplianceManager;
use Ebsis\PrestaShop\Support\CoreLoader;
use Ebsis\PrestaShop\Support\ShopKey;

class AdminEbsisComplianceController extends ModuleAdminController
{
    public function __construct()
    {
        $this->bootstrap = true;
        $this->display = 'view';
        parent::__construct();
        $this->meta_title = $this->module instanceof Module
            ? $this->module->l('EBSİS ETBİS')
            : 'EBSİS ETBİS';
    }

    public function initContent(): void
    {
        parent::initContent();

        if (!CoreLoader::isAvailable()) {
            $this->errors[] = CoreLoader::missingPackageMessage();
            $this->content .= '<div class="alert alert-danger">'
                . htmlspecialchars(CoreLoader::missingPackageMessage(), ENT_QUOTES, 'UTF-8')
                . '</div>';
            $this->context->smarty->assign('content', $this->content);

            return;
        }

        $manager = ComplianceManager::createDefault();
        $actionMessage = '';
        $actionError = '';
        $csvPreview = '';
        $validation = null;
        $qrFindings = [];
        $updateStatus = null;
        $report = null;

        try {
            if (Tools::isSubmit('submitEbsisExport')) {
                $report = $this->runExport($manager);
                $csvPreview = $report['csv'];
                $this->sendReportDownload($report);
            } elseif (Tools::isSubmit('submitEbsisValidate')) {
                $csv = (string) Tools::getValue('ebsis_csv_content', '');
                if ($csv === '' && isset($_FILES['ebsis_csv_file']['tmp_name']) && is_uploaded_file($_FILES['ebsis_csv_file']['tmp_name'])) {
                    $csv = (string) file_get_contents($_FILES['ebsis_csv_file']['tmp_name']);
                }
                $validation = $manager->validateCsv($csv, (string) Tools::getValue('ebsis_role', $manager->currentRole()));
                $actionMessage = $validation['valid']
                    ? $this->module->l('CSV validation passed.')
                    : $this->module->l('CSV validation failed.');
            } elseif (Tools::isSubmit('submitEbsisImportTemplate')) {
                $csv = '';
                if (isset($_FILES['ebsis_template_file']['tmp_name']) && is_uploaded_file($_FILES['ebsis_template_file']['tmp_name'])) {
                    $csv = (string) file_get_contents($_FILES['ebsis_template_file']['tmp_name']);
                }
                if ($csv === '') {
                    throw new RuntimeException($this->module->l('Upload the blank CSV template downloaded from e-Devlet.'));
                }
                $storeKey = (string) Tools::getValue('ebsis_store_key', '');
                $manager->importCustomTemplate(
                    (string) Tools::getValue('ebsis_role', $manager->currentRole()),
                    $csv,
                    $storeKey !== '' ? $storeKey : null
                );
                $actionMessage = $this->module->l('The e-Devlet CSV template was imported.');
            } elseif (Tools::isSubmit('submitEbsisQrScan')) {
                $qrFindings = $manager->scanLegacyQr();
                $actionMessage = $this->module->l('Legacy QR scan completed. The QR programme is discontinued; remove leftover snippets.');
            } elseif (Tools::isSubmit('submitEbsisUpdateCheck')) {
                $updateStatus = $manager->checkUpdates((string) Tools::getValue('ebsis_channel', 'stable'));
                $actionMessage = $this->module->l('Update check completed.');
            } elseif (Tools::isSubmit('submitEbsisDetectChanges')) {
                $events = $manager->detectChanges();
                $actionMessage = sprintf($this->module->l('Change detection finished. %d event(s) recorded.'), count($events));
            }
        } catch (Throwable $e) {
            $actionError = $e->getMessage();
        }

        $dashboard = $manager->dashboard();
        $this->context->smarty->assign([
            'ebsis_dashboard' => $dashboard,
            'ebsis_context' => ShopKey::contextLabel(),
            'ebsis_roles' => ComplianceManager::ROLES,
            'ebsis_current_role' => $manager->currentRole(),
            'ebsis_action_message' => $actionMessage,
            'ebsis_action_error' => $actionError,
            'ebsis_csv_preview' => $csvPreview,
            'ebsis_validation' => $validation,
            'ebsis_qr_findings' => $qrFindings,
            'ebsis_update_status' => $updateStatus,
            'ebsis_report' => $report,
            'ebsis_form_action' => self::$currentIndex . '&token=' . $this->token,
            'ebsis_module_dir' => _MODULE_DIR_ . 'ebsiscompliance/',
        ]);

        $template = _PS_MODULE_DIR_ . 'ebsiscompliance/views/templates/admin/dashboard.tpl';
        $this->content .= $this->context->smarty->fetch($template);
        $this->context->smarty->assign('content', $this->content);
    }

    /**
     * @return array<string, mixed>
     */
    private function runExport(ComplianceManager $manager): array
    {
        $role = (string) Tools::getValue('ebsis_role', $manager->currentRole());
        $consolidated = (bool) Tools::getValue('ebsis_consolidated', false);
        $storeKey = (string) Tools::getValue('ebsis_store_key', '');
        $vknGroup = (string) Tools::getValue('ebsis_vkn_group', '');
        $fromRaw = (string) Tools::getValue('ebsis_from', date('Y-m-01'));
        $toRaw = (string) Tools::getValue('ebsis_to', date('Y-m-t'));

        if ($role === 'hs_export') {
            $year = (int) Tools::getValue('ebsis_year', (int) date('Y') - 1);
            $fromRaw = sprintf('%04d-01-01', $year);
            $toRaw = sprintf('%04d-12-31', $year);
        }

        $from = new DateTimeImmutable($fromRaw . ' 00:00:00');
        $to = new DateTimeImmutable($toRaw . ' 23:59:59');

        return $manager->buildReport(
            $role,
            $storeKey !== '' ? $storeKey : null,
            $from,
            $to,
            $consolidated,
            $vknGroup !== '' ? $vknGroup : null
        );
    }

    /**
     * @param array<string, mixed> $report
     */
    private function sendReportDownload(array $report): void
    {
        if (headers_sent()) {
            return;
        }

        $files = is_array($report['files'] ?? null) ? $report['files'] : [];
        if (count($files) <= 1) {
            $csv = (string) ($files[0]['csv'] ?? $report['csv'] ?? '');
            $filename = (string) ($files[0]['filename'] ?? ('etbis-' . preg_replace('/[^a-z0-9_]+/', '-', (string) ($report['role'] ?? 'hs')) . '-' . date('Ymd') . '.csv'));
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            echo $csv;
            exit;
        }

        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException($this->module->l('Select one VKN group. ZIP export is not available on this server.'));
        }

        $tmp = tempnam(sys_get_temp_dir(), 'ebsis');
        if ($tmp === false) {
            throw new RuntimeException($this->module->l('Could not create a temporary ZIP file.'));
        }

        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new RuntimeException($this->module->l('Could not create a temporary ZIP file.'));
        }

        foreach ($files as $file) {
            $zip->addFromString((string) $file['filename'], (string) $file['csv']);
        }
        $zip->close();

        $zipName = 'etbis-' . preg_replace('/[^a-z0-9_]+/', '-', (string) ($report['role'] ?? 'hs')) . '-' . date('Ymd') . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zipName . '"');
        header('Content-Length: ' . (string) filesize($tmp));
        readfile($tmp);
        @unlink($tmp);
        exit;
    }
}
