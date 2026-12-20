<?php

declare(strict_types=1);

namespace Ebsis\Core\Updater;

use Ebsis\Core\Contracts\ConfigStorageInterface;

interface MigrationInterface
{
    public function getId(): string;

    public function getVersion(): string;

    public function getDescription(): string;

    public function up(ConfigStorageInterface $storage): void;

    public function down(ConfigStorageInterface $storage): void;
}
