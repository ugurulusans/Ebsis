<?php

declare(strict_types=1);

namespace Ebsis\OpenCart3\Migrations;

/**
 * Idempotent migration runner backed by `{DB_PREFIX}ebsis_migration_log`.
 */
final class MigrationRunner
{
    private object $db;
    private string $prefix;

    /** @var list<MigrationInterface> */
    private array $migrations;

    /**
     * @param list<MigrationInterface>|null $migrations
     */
    public function __construct(object $db, string $prefix, ?array $migrations = null)
    {
        $this->db = $db;
        $this->prefix = $prefix;
        $this->migrations = $migrations ?? [
            new Migration_0001_InitialSchema(),
        ];
    }

    public function ensureLogTable(): void
    {
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS `{$this->prefix}ebsis_migration_log` (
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

    /**
     * Runs all pending migrations in version order.
     *
     * @return array{applied: list<string>, skipped: list<string>, errors: list<string>}
     */
    public function runPending(int $storeId = 0): array
    {
        $this->ensureLogTable();

        $appliedVersions = $this->getAppliedVersions($storeId);
        $result = [
            'applied' => [],
            'skipped' => [],
            'errors' => [],
        ];

        $ordered = $this->migrations;
        usort($ordered, static fn (MigrationInterface $a, MigrationInterface $b): int => strcmp($a->getVersion(), $b->getVersion()));

        foreach ($ordered as $migration) {
            $version = $migration->getVersion();
            if (in_array($version, $appliedVersions, true)) {
                $result['skipped'][] = $version;
                continue;
            }

            $checksum = hash('sha256', $version . '|' . $migration->getDescription());
            $now = (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s');

            try {
                $migration->up($this->db, $this->prefix);
                $this->db->query(
                    "INSERT INTO `{$this->prefix}ebsis_migration_log`
                        (`store_id`, `version`, `description`, `checksum`, `status`, `executed_at`, `notes`)
                     VALUES (
                        " . (int) $storeId . ",
                        '" . $this->db->escape($version) . "',
                        '" . $this->db->escape($migration->getDescription()) . "',
                        '" . $this->db->escape($checksum) . "',
                        'applied',
                        '" . $this->db->escape($now) . "',
                        ''
                     )
                     ON DUPLICATE KEY UPDATE
                        `status` = 'applied',
                        `executed_at` = VALUES(`executed_at`),
                        `notes` = ''"
                );
                $result['applied'][] = $version;
            } catch (\Throwable $e) {
                $errorMsg = $version . ': ' . $e->getMessage();
                $result['errors'][] = $errorMsg;
                $this->db->query(
                    "INSERT INTO `{$this->prefix}ebsis_migration_log`
                        (`store_id`, `version`, `description`, `checksum`, `status`, `executed_at`, `notes`)
                     VALUES (
                        " . (int) $storeId . ",
                        '" . $this->db->escape($version) . "',
                        '" . $this->db->escape($migration->getDescription()) . "',
                        '" . $this->db->escape($checksum) . "',
                        'failed',
                        '" . $this->db->escape($now) . "',
                        '" . $this->db->escape($e->getMessage()) . "'
                     )
                     ON DUPLICATE KEY UPDATE
                        `status` = 'failed',
                        `executed_at` = VALUES(`executed_at`),
                        `notes` = VALUES(`notes`)"
                );
                break;
            }
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    public function getAppliedVersions(int $storeId = 0): array
    {
        $this->ensureLogTable();

        $query = $this->db->query(
            "SELECT `version` FROM `{$this->prefix}ebsis_migration_log`
             WHERE `store_id` = " . (int) $storeId . " AND `status` = 'applied'
             ORDER BY `version` ASC"
        );

        $versions = [];
        foreach ($query->rows as $row) {
            $versions[] = (string) $row['version'];
        }

        return $versions;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getHistory(int $storeId = 0): array
    {
        $this->ensureLogTable();

        $query = $this->db->query(
            "SELECT * FROM `{$this->prefix}ebsis_migration_log`
             WHERE `store_id` = " . (int) $storeId . "
             ORDER BY `migration_id` DESC"
        );

        return $query->rows;
    }

    /**
     * @return list<string>
     */
    public function getPendingVersions(int $storeId = 0): array
    {
        $applied = $this->getAppliedVersions($storeId);
        $pending = [];

        foreach ($this->migrations as $migration) {
            if (!in_array($migration->getVersion(), $applied, true)) {
                $pending[] = $migration->getVersion();
            }
        }

        sort($pending);

        return $pending;
    }
}
