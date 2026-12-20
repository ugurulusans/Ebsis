<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Console\Command;

use Ebsis\Compliance\Adapter\ConfigStorageAdapter;
use Ebsis\Compliance\Adapter\StoreContextResolver;
use Ebsis\Compliance\Model\ComplianceService;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI command: `bin/magento ebsis:compliance:status`
 * Displays multi-store ETBIS configuration scope summary, pending 30-day change events,
 * upcoming filing deadlines, optional legacy QR scan results, and module update status.
 */
class StatusCommand extends Command
{
    private const OPT_STORE = 'store';
    private const OPT_FORMAT = 'format';
    private const OPT_SCAN_QR = 'scan-qr';
    private const OPT_CHECK_UPDATES = 'check-updates';

    public function __construct(
        private readonly State $appState,
        private readonly StoreContextResolver $storeContextResolver,
        private readonly ConfigStorageAdapter $configStorageAdapter,
        private readonly ComplianceService $complianceService
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ebsis:compliance:status')
            ->setDescription('Show ETBIS / EBSIS compliance status across Magento Websites and Store Views')
            ->addOption(self::OPT_STORE, 's', InputOption::VALUE_OPTIONAL, 'Filter by store key (e.g. store:default or website:base)')
            ->addOption(self::OPT_FORMAT, 'f', InputOption::VALUE_OPTIONAL, 'Output format: table or json', 'table')
            ->addOption(self::OPT_SCAN_QR, null, InputOption::VALUE_NONE, 'Run post-2025 legacy ETBIS QR remnant scan')
            ->addOption(self::OPT_CHECK_UPDATES, null, InputOption::VALUE_NONE, 'Query live EBSIS release manifest for updates');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->ensureAreaCode();

        $storeFilter = trim((string) ($input->getOption(self::OPT_STORE) ?? ''));
        $format = strtolower(trim((string) ($input->getOption(self::OPT_FORMAT) ?? 'table')));
        $runQrScan = (bool) $input->getOption(self::OPT_SCAN_QR);
        $runUpdateCheck = (bool) $input->getOption(self::OPT_CHECK_UPDATES);

        $hierarchy = $this->storeContextResolver->getStoreHierarchySummary();
        if ($storeFilter !== '') {
            $hierarchy = array_values(array_filter(
                $hierarchy,
                static fn (array $row): bool => (string) $row['store_key'] === $storeFilter
                    || (string) $row['store_code'] === $storeFilter
                    || (string) $row['website_code'] === $storeFilter
            ));
        }

        $pendingChanges = $this->configStorageAdapter->getPendingChangeEvents($storeFilter !== '' ? $storeFilter : null, 50);

        $reminders = [];
        $stores = $storeFilter !== ''
            ? array_filter([$this->storeContextResolver->getStore($storeFilter)])
            : $this->storeContextResolver->getActiveStores();

        foreach ($stores as $store) {
            foreach ($this->complianceService->getRemindersForStore($store) as $reminder) {
                $reminders[] = $reminder->toArray();
            }
        }

        $qrFindings = [];
        if ($runQrScan) {
            foreach ($this->complianceService->scanLegacyQrRemnants($storeFilter !== '' ? $storeFilter : null) as $finding) {
                $qrFindings[] = $finding->toArray();
            }
        }

        $updateStatus = $runUpdateCheck
            ? $this->complianceService->checkForUpdates()
            : $this->complianceService->getLastUpdateCheck();

        $payload = [
            'module' => $this->complianceService->getInstalledPackageMeta(),
            'scope_mode' => $this->storeContextResolver->getGlobalScopeMode(),
            'stores' => $hierarchy,
            'pending_change_events' => $pendingChanges,
            'upcoming_reminders' => $reminders,
            'legacy_qr_findings' => $qrFindings,
            'update_status' => $updateStatus,
        ];

        if ($format === 'json') {
            $output->writeln((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return Command::SUCCESS;
        }

        $output->writeln(sprintf(
            '<info>EBSIS / ETBIS Compliance Status (Module v%s | Scope Mode: %s)</info>',
            (string) ($payload['module']['version'] ?? '0.1.0'),
            $payload['scope_mode']
        ));
        $output->writeln('<comment>Notice: No public ETBIS API exists for standard HS; changes must be filed on e-Devlet within 30 days and bulk reports uploaded as CSV.</comment>');
        $output->writeln('');

        $storeTable = new Table($output);
        $storeTable->setHeaders(['Store Key', 'Website', 'Store View', 'Role', 'Active', 'Domain', 'Currency']);
        foreach ($hierarchy as $row) {
            $storeTable->addRow([
                (string) $row['store_key'],
                (string) $row['website_code'],
                (string) $row['store_code'],
                (string) $row['role'],
                !empty($row['enabled']) ? 'yes' : 'no',
                (string) $row['domain'],
                (string) $row['currency'],
            ]);
        }
        $storeTable->render();

        $output->writeln('');
        $output->writeln(sprintf('<info>Pending 30-Day Change Events: %d</info>', count($pendingChanges)));
        if ($pendingChanges !== []) {
            $changeTable = new Table($output);
            $changeTable->setHeaders(['ID', 'Store Key', 'Category', 'Field', 'Severity', 'Due At (UTC)']);
            foreach ($pendingChanges as $event) {
                $changeTable->addRow([
                    (string) $event['event_id'],
                    (string) $event['store_key'],
                    (string) $event['category'],
                    (string) $event['field_name'],
                    (string) $event['severity'],
                    (string) $event['due_at'],
                ]);
            }
            $changeTable->render();
        }

        $output->writeln('');
        $output->writeln(sprintf('<info>Upcoming Deadlines & Reminders: %d</info>', count($reminders)));
        if ($reminders !== []) {
            $remTable = new Table($output);
            $remTable->setHeaders(['Store Key', 'Type', 'Period', 'Title', 'Due At', 'Status']);
            foreach ($reminders as $rem) {
                $remTable->addRow([
                    (string) $rem['store_key'],
                    (string) $rem['type'],
                    (string) $rem['period_label'],
                    (string) $rem['title'],
                    substr((string) $rem['due_at'], 0, 10),
                    (string) $rem['status'],
                ]);
            }
            $remTable->render();
        }

        if ($runQrScan) {
            $output->writeln('');
            $output->writeln(sprintf('<info>Post-2025 Legacy ETBIS QR Remnants Found: %d</info>', count($qrFindings)));
            foreach ($qrFindings as $finding) {
                $output->writeln(sprintf(
                    ' - [%s] %s (line %d): %s',
                    (string) $finding['type'],
                    (string) $finding['source'],
                    (int) $finding['line_number'],
                    (string) $finding['matched_snippet']
                ));
            }
        }

        return Command::SUCCESS;
    }

    private function ensureAreaCode(): void
    {
        try {
            $this->appState->setAreaCode(Area::AREA_ADMINHTML);
        } catch (LocalizedException) {
            // Area code already set
        }
    }
}
