<?php

declare(strict_types=1);

namespace Ebsis\Core\Models;

final class ReminderItem
{
    public const TYPE_ANNUAL_CROSS_BORDER = 'annual_cross_border';
    public const TYPE_MONTHLY_CSV = 'monthly_csv';
    public const TYPE_CONFIG_CHANGE = 'config_change';

    public const STATUS_UPCOMING = 'upcoming';
    public const STATUS_DUE_SOON = 'due_soon';
    public const STATUS_OVERDUE = 'overdue';
    public const STATUS_SUBMITTED = 'submitted';

    public function __construct(
        public readonly string $id,
        public readonly string $storeKey,
        public readonly string $type,
        public readonly string $title,
        public readonly string $periodLabel,
        public readonly \DateTimeImmutable $dueAt,
        public readonly string $status = self::STATUS_UPCOMING,
        public readonly ?\DateTimeImmutable $submittedAt = null,
        public readonly ?string $archiveHash = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'store_key' => $this->storeKey,
            'type' => $this->type,
            'title' => $this->title,
            'period_label' => $this->periodLabel,
            'due_at' => $this->dueAt->format(\DateTimeInterface::ATOM),
            'status' => $this->status,
            'submitted_at' => $this->submittedAt?->format(\DateTimeInterface::ATOM),
            'archive_hash' => $this->archiveHash,
        ];
    }
}
