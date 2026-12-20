<?php

declare(strict_types=1);

namespace Ebsis\Core\Contracts;

interface UpdateFeedClientInterface
{
    /**
     * @return array<string, mixed>
     */
    public function fetchManifest(string $channel = 'stable'): array;
}
