<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * ETBIS entity role options aligned with Ministry of Trade obligations.
 */
class Role implements OptionSourceInterface
{
    public const ROLE_HS = 'hs';
    public const ROLE_HS_EXPORT = 'hs_export';
    public const ROLE_AHS = 'ahs';
    public const ROLE_INFRASTRUCTURE = 'infrastructure';

    /**
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            [
                'value' => self::ROLE_HS,
                'label' => __('HS - Standard Service Provider (e-Devlet + 30-Day Change Tracking)'),
            ],
            [
                'value' => self::ROLE_HS_EXPORT,
                'label' => __('HS Export - Cross-Border Service Provider (Annual March 31 CSV)'),
            ],
            [
                'value' => self::ROLE_AHS,
                'label' => __('AHS - Intermediary / Marketplace Provider (Monthly CSV)'),
            ],
            [
                'value' => self::ROLE_INFRASTRUCTURE,
                'label' => __('Infrastructure Provider (Monthly CSV)'),
            ],
        ];
    }
}
