<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Console\Command;

use Ebsis\Compliance\Model\ComplianceService;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI command: `bin/magento ebsis:compliance:export`
 * Generates, validates, and saves an ETBIS-compliant CSV report (dot decimal separator,
 * single header row on empty periods) for a given Magento Website or Store View.
 */
class ExportReportCommand extends Command
{
    private const OPT_STORE = 'store';
    private const OPT_TYPE = 'type';
    private const OPT_PERIOD = 'period';
    private const OPT_OUTPUT = 'output';

    public function __construct(
        private readonly State $appState,
        private readonly ComplianceService $complianceService
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ebsis:compliance:export')
            ->setDescription('Export and validate an ETBIS CSV report for a Magento Website or Store View')
            ->addOption(
                self::OPT_STORE,
                's',
                InputOption::VALUE_REQUIRED,
                'Store key (e.g. store:default or website:base)'
            )
            ->addOption(
                self::OPT_TYPE,
                't',
                InputOption::VALUE_OPTIONAL,
                'Report type: hs_export, ahs, or infrastructure',
                ComplianceService::REPORT_CROSS_BORDER
            )
            ->addOption(
                self::OPT_PERIOD,
                'p',
                InputOption::VALUE_OPTIONAL,
                'Reporting period (YYYY for hs_export, YYYY-MM for ahs/infrastructure)',
                ''
            )
            ->addOption(
                self::OPT_OUTPUT,
                'o',
                InputOption::VALUE_OPTIONAL,
                'Optional output file path (prints CSV to stdout if omitted)'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->ensureAreaCode();

        $storeKey = trim((string) ($input->getOption(self::OPT_STORE) ?? ''));
        $reportType = trim((string) ($input->getOption(self::OPT_TYPE) ?? ComplianceService::REPORT_CROSS_BORDER));
        $period = trim((string) ($input->getOption(self::OPT_PERIOD) ?? ''));
        $outputPath = trim((string) ($input->getOption(self::OPT_OUTPUT) ?? ''));

        if ($storeKey === '') {
            $output->writeln('<error>Missing required option --store (e.g. --store=store:default or --store=website:base).</error>');
            return Command::FAILURE;
        }

        try {
            $export = $this->complianceService->exportCsvReport($storeKey, $reportType, $period);
            $validation = $export['validation'];

            if ($outputPath !== '') {
                $dir = dirname($outputPath);
                if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                    throw new \RuntimeException(sprintf('Unable to create output directory: %s', $dir));
                }

                if (file_put_contents($outputPath, $export['content']) === false) {
                    throw new \RuntimeException(sprintf('Unable to write CSV file to: %s', $outputPath));
                }

                $output->writeln(sprintf(
                    '<info>Exported %s (%d data rows, period: %s) to %s</info>',
                    $export['filename'],
                    $export['row_count'],
                    $export['period'],
                    $outputPath
                ));
            } else {
                $output->write($export['content']);
            }

            foreach ((array) ($validation['warnings'] ?? []) as $warning) {
                $message = is_array($warning)
                    ? sprintf('[L%d:%s] %s', (int) ($warning['line'] ?? 0), (string) ($warning['code'] ?? 'WARN'), (string) ($warning['message'] ?? ''))
                    : (string) $warning;
                $output->writeln('<comment>[WARNING] ' . $message . '</comment>');
            }

            if (empty($validation['valid'])) {
                foreach ((array) ($validation['errors'] ?? []) as $error) {
                    $message = is_array($error)
                        ? sprintf('[L%d:%s] %s', (int) ($error['line'] ?? 0), (string) ($error['code'] ?? 'ERROR'), (string) ($error['message'] ?? ''))
                        : (string) $error;
                    $output->writeln('<error>[VALIDATION ERROR] ' . $message . '</error>');
                }
                return Command::FAILURE;
            }

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('<error>ETBIS CSV export failed: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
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
