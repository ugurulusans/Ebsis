<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * Multi-store reporting granularity for Magento Websites and Store Views.
 */
class ScopeMode implements OptionSourceInterface
{
    public const MODE_STORE_VIEW = 'store_view';
    public const MODE_WEBSITE = 'website';

    /**
     * @return array<int, array{value: string, label: \Magento\Framework\Phrase}>
     */
    public function toOptionArray(): array
    {
        return [
            [
                'value' => self::MODE_STORE_VIEW,
                'label' => __('Per Store View (Separate ETBIS unit per Store View)'),
            ],
            [
                'value' => self::MODE_WEBSITE,
                'label' => __('Per Website (Aggregate all Store Views under each Website)'),
            ],
        ];
    }
}
