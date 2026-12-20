<?php

declare(strict_types=1);

namespace Ebsis\OpenCart3\Migrations;

/**
 * Initial EBSIS ETBIS compliance schema for OpenCart 3.x.
 *
 * All compliance tables include a mandatory `store_id` column for OpenCart multistore isolation.
 */
final class Migration_0001_InitialSchema implements MigrationInterface
{
    public function getVersion(): string
    {
        return '0001_initial_schema';
    }

    public function getDescription(): string
    {
        return 'Create oc_ebsis_snapshot, oc_ebsis_change_event, oc_ebsis_archive, and oc_ebsis_migration_log tables with multistore store_id support.';
    }

    public function up(object $db, string $prefix): void
    {
        $db->query(
            "CREATE TABLE IF NOT EXISTS `{$prefix}ebsis_snapshot` (
                `snapshot_id` INT(11) NOT NULL AUTO_INCREMENT,
                `store_id` INT(11) NOT NULL DEFAULT 0,
                `role` VARCHAR(32) NOT NULL DEFAULT 'hs',
                `snapshot_hash` CHAR(64) NOT NULL,
                `payload_json` LONGTEXT NOT NULL,
                `captured_at` DATETIME NOT NULL,
                `created_by` VARCHAR(96) NOT NULL DEFAULT 'system',
                PRIMARY KEY (`snapshot_id`),
                KEY `idx_ebsis_snapshot_store_date` (`store_id`, `captured_at`),
                KEY `idx_ebsis_snapshot_hash` (`store_id`, `snapshot_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->query(
            "CREATE TABLE IF NOT EXISTS `{$prefix}ebsis_change_event` (
                `event_id` INT(11) NOT NULL AUTO_INCREMENT,
                `store_id` INT(11) NOT NULL DEFAULT 0,
                `field_key` VARCHAR(128) NOT NULL,
                `category` VARCHAR(64) NOT NULL DEFAULT 'general',
                `old_value` TEXT NULL,
                `new_value` TEXT NULL,
                `severity` VARCHAR(16) NOT NULL DEFAULT 'warning',
                `detected_at` DATETIME NOT NULL,
                `due_at` DATETIME NOT NULL,
                `status` VARCHAR(24) NOT NULL DEFAULT 'pending',
                `acknowledged_at` DATETIME NULL DEFAULT NULL,
                `note` VARCHAR(255) NOT NULL DEFAULT '',
                PRIMARY KEY (`event_id`),
                KEY `idx_ebsis_change_store_status` (`store_id`, `status`, `due_at`),
                KEY `idx_ebsis_change_detected` (`store_id`, `detected_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->query(
            "CREATE TABLE IF NOT EXISTS `{$prefix}ebsis_archive` (
                `archive_id` INT(11) NOT NULL AUTO_INCREMENT,
                `store_id` INT(11) NOT NULL DEFAULT 0,
                `report_type` VARCHAR(48) NOT NULL,
                `period_label` VARCHAR(32) NOT NULL,
                `filename` VARCHAR(191) NOT NULL,
                `row_count` INT(11) NOT NULL DEFAULT 0,
                `sha256` CHAR(64) NOT NULL,
                `csv_content` LONGTEXT NOT NULL,
                `validation_status` VARCHAR(24) NOT NULL DEFAULT 'valid',
                `validation_notes` TEXT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`archive_id`),
                KEY `idx_ebsis_archive_store_type` (`store_id`, `report_type`, `period_label`),
                KEY `idx_ebsis_archive_created` (`store_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $db->query(
            "CREATE TABLE IF NOT EXISTS `{$prefix}ebsis_migration_log` (
                `migration_id` INT(11) NOT NULL AUTO_INCREMENT,
                `store_id` INT(11) NOT NULL DEFAULT 0,
                `version` VARCHAR(64) NOT NULL,
                `description` VARCHAR(255) NOT NULL DEFAULT '',
                `checksum` CHAR(64) NOT NULL DEFAULT '',
                `status` VARCHAR(24) NOT NULL DEFAULT 'applied',
                `executed_at` DATETIME NOT NULL,
                `notes` TEXT NULL,
                PRIMARY KEY (`migration_id`),
                UNIQUE KEY `uniq_ebsis_migration_store_ver` (`store_id`, `version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    public function down(object $db, string $prefix): void
    {
        $db->query("DROP TABLE IF EXISTS `{$prefix}ebsis_change_event`");
        $db->query("DROP TABLE IF EXISTS `{$prefix}ebsis_archive`");
        $db->query("DROP TABLE IF EXISTS `{$prefix}ebsis_snapshot`");
        $db->query("DROP TABLE IF EXISTS `{$prefix}ebsis_migration_log`");
    }
}
