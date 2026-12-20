<?php

declare(strict_types=1);

namespace Ebsis\Core\Models;

final class ChangeEvent
{
    public const SEVERITY_INFO = 'info';
    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_CRITICAL = 'critical';

    public function __construct(
        public readonly string $storeKey,
        public readonly string $field,
        public readonly mixed $previousValue,
        public readonly mixed $currentValue,
        public readonly \DateTimeImmutable $detectedAt,
        public readonly \DateTimeImmutable $dueAt,
        public readonly string $severity = self::SEVERITY_WARNING,
        public readonly string $description = '',
    ) {
    }

    public function getRemainingDays(\DateTimeImmutable $referenceDate): int
    {
        $diff = $referenceDate->diff($this->dueAt);
        $days = (int) $diff->format('%r%a');

        return $days;
    }

    public function isOverdue(\DateTimeImmutable $referenceDate): bool
    {
        return $referenceDate > $this->dueAt;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'store_key' => $this->storeKey,
            'field' => $this->field,
            'previous_value' => $this->previousValue,
            'current_value' => $this->currentValue,
            'detected_at' => $this->detectedAt->format(\DateTimeInterface::ATOM),
            'due_at' => $this->dueAt->format(\DateTimeInterface::ATOM),
            'severity' => $this->severity,
            'description' => $this->description,
        ];
    }
}
