<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Setup\Patch\Data;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\PatchVersionInterface;

/**
 * Idempotent data patch that initializes baseline ETBIS compliance configuration
 * and schema version markers compatible with ebsis-core migrations.
 */
class InitializeDefaultSettings implements DataPatchInterface, PatchVersionInterface
{
    private const DEFAULT_CONFIG_MAP = [
        'ebsis_compliance/general/enabled' => '1',
        'ebsis_compliance/general/role' => 'hs',
        'ebsis_compliance/general/scope_mode' => 'store_view',
        'ebsis_compliance/general/origin_country' => 'TR',
        'ebsis_compliance/registration/infrastructure_provider' => 'Magento 2 / Adobe Commerce',
        'ebsis_compliance/reporting/include_canceled_orders' => '0',
        'ebsis_compliance/reporting/include_refunded_orders' => '1',
        'ebsis_compliance/reporting/fallback_try_rates_json' => '{"USD":35.0,"EUR":38.0,"GBP":44.0}',
        'ebsis_compliance/notifications/reminder_days_before' => '15',
        'ebsis_compliance/notifications/change_alert_window_days' => '30',
        'ebsis_compliance/updates/auto_check_enabled' => '1',
        'ebsis_compliance/updates/channel' => 'stable',
        'ebsis_compliance/updates/feed_url' => 'https://releases.ebsis.org/manifest.json',
        'ebsis_compliance/internal/schema_version' => '0.1.0',
        'ebsis_compliance/internal/core_compat_version' => '0.1.0',
    ];

    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly WriterInterface $configWriter
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply(): self
    {
        $this->moduleDataSetup->getConnection()->startSetup();

        try {
            $table = $this->moduleDataSetup->getTable('core_config_data');
            $connection = $this->moduleDataSetup->getConnection();

            foreach (self::DEFAULT_CONFIG_MAP as $path => $defaultValue) {
                $existing = $connection->fetchOne(
                    $connection->select()
                        ->from($table, ['value'])
                        ->where('scope = ?', ScopeConfigInterface::SCOPE_TYPE_DEFAULT)
                        ->where('scope_id = ?', 0)
                        ->where('path = ?', $path)
                );

                // Strictly idempotent: never overwrite administrator-configured values
                if ($existing === false && $this->scopeConfig->getValue($path) === null) {
                    $this->configWriter->save(
                        $path,
                        $defaultValue,
                        ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
                        0
                    );
                }
            }
        } finally {
            $this->moduleDataSetup->getConnection()->endSetup();
        }

        return $this;
    }

    /**
     * @inheritDoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getAliases(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public static function getVersion(): string
    {
        return '0.1.0';
    }
}
