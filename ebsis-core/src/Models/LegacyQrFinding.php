<?php

declare(strict_types=1);

namespace Ebsis\Core\Models;

/**
 * 2025 Agustos/Eylul itibariyla kaldirilan eski ETBIS karekod kalintisi bulgusu.
 */
final class LegacyQrFinding
{
    public const TYPE_SCRIPT = 'legacy_qr_script';
    public const TYPE_LINK = 'legacy_qr_link';
    public const TYPE_IMAGE = 'legacy_qr_image';
    public const TYPE_CONTAINER = 'legacy_qr_container';

    public function __construct(
        public readonly string $source,
        public readonly string $type,
        public readonly string $matchedSnippet,
        public readonly int $lineNumber,
        public readonly string $recommendation,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'type' => $this->type,
            'matched_snippet' => $this->matchedSnippet,
            'line_number' => $this->lineNumber,
            'recommendation' => $this->recommendation,
        ];
    }
}
