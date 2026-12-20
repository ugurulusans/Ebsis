<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * Release channel options for EBSIS update manifest checks.
 */
class Channel implements OptionSourceInterface
{
    public const CHANNEL_STABLE = 'stable';
    public const CHANNEL_BETA = 'beta';
    public const CHANNEL_RC = 'rc';

    /**
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            [
                'value' => self::CHANNEL_STABLE,
                'label' => __('Stable (Recommended for Production)'),
            ],
            [
                'value' => self::CHANNEL_RC,
                'label' => __('Release Candidate (RC)'),
            ],
            [
                'value' => self::CHANNEL_BETA,
                'label' => __('Beta (Staging / Pre-release Testing)'),
            ],
        ];
    }
}
