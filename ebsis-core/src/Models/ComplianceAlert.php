<?php

declare(strict_types=1);

namespace Ebsis\Core\Models;

final class ComplianceAlert
{
    public const LEVEL_INFO = 'info';
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_ERROR = 'error';

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string $code,
        public readonly string $storeKey,
        public readonly string $level,
        public readonly string $title,
        public readonly string $message,
        public readonly ?\DateTimeImmutable $dueAt = null,
        public readonly array $context = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'store_key' => $this->storeKey,
            'level' => $this->level,
            'title' => $this->title,
            'message' => $this->message,
            'due_at' => $this->dueAt?->format(\DateTimeInterface::ATOM),
            'context' => $this->context,
        ];
    }
}
