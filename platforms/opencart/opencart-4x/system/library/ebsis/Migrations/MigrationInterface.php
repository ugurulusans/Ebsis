<?php

declare(strict_types=1);

namespace Ebsis\OpenCart4\Migrations;

interface MigrationInterface
{
    public function getVersion(): string;

    public function getDescription(): string;

    public function up(object $db, string $prefix): void;

    public function down(object $db, string $prefix): void;
}
