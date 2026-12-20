<?php

declare(strict_types=1);

require_once DIR_SYSTEM . 'library/ebsis/bootstrap.php';

use Ebsis\OpenCart3\Bootstrap;
use Ebsis\OpenCart3\Migrations\MigrationRunner;

/**
 * OpenCart 3.x Admin Model for EBSIS ETBIS Compliance.
 *
 * Manages multistore-isolated (`store_id`) tables:
 * - {DB_PREFIX}ebsis_snapshot
 * - {DB_PREFIX}ebsis_change_event
 * - {DB_PREFIX}ebsis_archive
 * - {DB_PREFIX}ebsis_migration_log
 */
class ModelExtensionModuleEbsisCompliance extends Model
{
    public function __construct($registry)
    {
        parent::__construct($registry);
        Bootstrap::init();
    }

    /**
     * Runs initial schema migration on install.
     *
     * @return array{applied: list<string>, skipped: list<string>, errors: list<string>}
     */
    public function install(): array
    {
        $runner = new MigrationRunner($this->db, DB_PREFIX);
        return $runner->runPending(0);
    }

    /**
     * Optionally removes module tables. By default preserves compliance records for legal audit trails.
     */
    public function uninstall(bool $purgeTables = false): void
    {
        if (!$purgeTables) {
            return;
        }

        $prefix = DB_PREFIX;
        $this->db->query("DROP TABLE IF EXISTS `{$prefix}ebsis_change_event`");
        $this->db->query("DROP TABLE IF EXISTS `{$prefix}ebsis_archive`");
        $this->db->query("DROP TABLE IF EXISTS `{$prefix}ebsis_snapshot`");
        $this->db->query("DROP TABLE IF EXISTS `{$prefix}ebsis_migration_log`");
    }

    /**
     * Runs any pending database migrations.
     *
     * @return array{applied: list<string>, skipped: list<string>, errors: list<string>}
     */
    public function upgrade(int $storeId = 0): array
    {
        $runner = new MigrationRunner($this->db, DB_PREFIX);
        return $runner->runPending($storeId);
    }

    /**
     * @return list<string>
     */
    public function getPendingMigrations(int $storeId = 0): array
    {
        $runner = new MigrationRunner($this->db, DB_PREFIX);
        return $runner->getPendingVersions($storeId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getMigrationHistory(int $storeId = 0): array
    {
        $runner = new MigrationRunner($this->db, DB_PREFIX);
        return $runner->getHistory($storeId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getSnapshots(int $storeId, int $limit = 20): array
    {
        $prefix = DB_PREFIX;
        $limit = max(1, min(100, $limit));
        $query = $this->db->query(
            "SELECT * FROM `{$prefix}ebsis_snapshot`
             WHERE `store_id` = " . (int) $storeId . "
             ORDER BY `captured_at` DESC, `snapshot_id` DESC
             LIMIT " . (int) $limit
        );

        return $query->rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLatestSnapshotRow(int $storeId): ?array
    {
        $prefix = DB_PREFIX;
        $query = $this->db->query(
            "SELECT * FROM `{$prefix}ebsis_snapshot`
             WHERE `store_id` = " . (int) $storeId . "
             ORDER BY `captured_at` DESC, `snapshot_id` DESC
             LIMIT 1"
        );

        return !empty($query->row) ? $query->row : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function saveSnapshotRow(int $storeId, string $role, array $payload, string $createdBy = 'admin'): int
    {
        $prefix = DB_PREFIX;
        $payloadJson = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hash = hash('sha256', $payloadJson);
        $now = (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s');

        $this->db->query(
            "INSERT INTO `{$prefix}ebsis_snapshot`
                (`store_id`, `role`, `snapshot_hash`, `payload_json`, `captured_at`, `created_by`)
             VALUES (
                " . (int) $storeId . ",
                '" . $this->db->escape($role) . "',
                '" . $this->db->escape($hash) . "',
                '" . $this->db->escape($payloadJson) . "',
                '" . $this->db->escape($now) . "',
                '" . $this->db->escape($createdBy) . "'
             )"
        );

        return (int) $this->db->getLastId();
    }

    /**
     * @param array<string, mixed> $event
     */
    public function recordChangeEvent(int $storeId, array $event): int
    {
        $prefix = DB_PREFIX;
        $detectedAt = (string) ($event['detected_at'] ?? (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s'));
        $dueAt = (string) ($event['due_at'] ?? (new \DateTimeImmutable($detectedAt))->modify('+30 days')->format('Y-m-d H:i:s'));

        $this->db->query(
            "INSERT INTO `{$prefix}ebsis_change_event`
                (`store_id`, `field_key`, `category`, `old_value`, `new_value`, `severity`, `detected_at`, `due_at`, `status`, `note`)
             VALUES (
                " . (int) $storeId . ",
                '" . $this->db->escape((string) ($event['field_key'] ?? 'unknown')) . "',
                '" . $this->db->escape((string) ($event['category'] ?? 'general')) . "',
                '" . $this->db->escape((string) ($event['old_value'] ?? '')) . "',
                '" . $this->db->escape((string) ($event['new_value'] ?? '')) . "',
                '" . $this->db->escape((string) ($event['severity'] ?? 'warning')) . "',
                '" . $this->db->escape($detectedAt) . "',
                '" . $this->db->escape($dueAt) . "',
                'pending',
                '" . $this->db->escape((string) ($event['note'] ?? '')) . "'
             )"
        );

        return (int) $this->db->getLastId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getChangeEvents(int $storeId, ?string $status = null, int $limit = 50): array
    {
        $prefix = DB_PREFIX;
        $limit = max(1, min(200, $limit));
        $sql = "SELECT * FROM `{$prefix}ebsis_change_event` WHERE `store_id` = " . (int) $storeId;

        if ($status !== null && $status !== '') {
            $sql .= " AND `status` = '" . $this->db->escape($status) . "'";
        }

        $sql .= " ORDER BY FIELD(`status`, 'pending', 'acknowledged'), `due_at` ASC, `event_id` DESC LIMIT " . (int) $limit;

        $query = $this->db->query($sql);
        return $query->rows;
    }

    public function acknowledgeChangeEvent(int $storeId, int $eventId, string $note = ''): void
    {
        $prefix = DB_PREFIX;
        $now = (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s');

        $this->db->query(
            "UPDATE `{$prefix}ebsis_change_event`
             SET `status` = 'acknowledged',
                 `acknowledged_at` = '" . $this->db->escape($now) . "',
                 `note` = '" . $this->db->escape($note) . "'
             WHERE `store_id` = " . (int) $storeId . "
               AND `event_id` = " . (int) $eventId
        );
    }

    /**
     * @param array<string, mixed> $archive
     */
    public function saveArchive(int $storeId, array $archive): int
    {
        $prefix = DB_PREFIX;
        $csvContent = (string) ($archive['csv_content'] ?? '');
        $sha256 = hash('sha256', $csvContent);
        $now = (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s');

        $this->db->query(
            "INSERT INTO `{$prefix}ebsis_archive`
                (`store_id`, `report_type`, `period_label`, `filename`, `row_count`, `sha256`, `csv_content`, `validation_status`, `validation_notes`, `created_at`)
             VALUES (
                " . (int) $storeId . ",
                '" . $this->db->escape((string) ($archive['report_type'] ?? 'hs_export_annual')) . "',
                '" . $this->db->escape((string) ($archive['period_label'] ?? '')) . "',
                '" . $this->db->escape((string) ($archive['filename'] ?? 'etbis-report.csv')) . "',
                " . (int) ($archive['row_count'] ?? 0) . ",
                '" . $this->db->escape($sha256) . "',
                '" . $this->db->escape($csvContent) . "',
                '" . $this->db->escape((string) ($archive['validation_status'] ?? 'valid')) . "',
                '" . $this->db->escape((string) ($archive['validation_notes'] ?? '')) . "',
                '" . $this->db->escape($now) . "'
             )"
        );

        return (int) $this->db->getLastId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getArchives(int $storeId, int $limit = 30): array
    {
        $prefix = DB_PREFIX;
        $limit = max(1, min(100, $limit));
        $query = $this->db->query(
            "SELECT `archive_id`, `store_id`, `report_type`, `period_label`, `filename`, `row_count`, `sha256`, `validation_status`, `validation_notes`, `created_at`
             FROM `{$prefix}ebsis_archive`
             WHERE `store_id` = " . (int) $storeId . "
             ORDER BY `created_at` DESC, `archive_id` DESC
             LIMIT " . (int) $limit
        );

        return $query->rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getArchiveById(int $storeId, int $archiveId): ?array
    {
        $prefix = DB_PREFIX;
        $query = $this->db->query(
            "SELECT * FROM `{$prefix}ebsis_archive`
             WHERE `store_id` = " . (int) $storeId . "
               AND `archive_id` = " . (int) $archiveId . "
             LIMIT 1"
        );

        return !empty($query->row) ? $query->row : null;
    }

    /**
     * Collects text/HTML sources for the selected store to scan for deprecated ETBIS QR remnants
     * (discontinued Aug/Sep 2025).
     *
     * @return array<string, string> Map of source identifier => content
     */
    public function collectLegacyQrSources(int $storeId): array
    {
        $prefix = DB_PREFIX;
        $sources = [];

        // 1. Store settings (analytics, custom footer/header code, meta descriptions)
        $settingQuery = $this->db->query(
            "SELECT `code`, `key`, `value`
             FROM `{$prefix}setting`
             WHERE `store_id` = " . (int) $storeId . "
               AND (`value` LIKE '%etbis%' OR `value` LIKE '%ETBIS%' OR `value` LIKE '%karekod%' OR `value` LIKE '%eticaret.gov.tr%')"
        );
        foreach ($settingQuery->rows as $row) {
            $label = 'setting:' . $row['code'] . '.' . $row['key'] . ' (store_id=' . $storeId . ')';
            $sources[$label] = (string) $row['value'];
        }

        // 2. HTML Content modules (`oc_module` where code = 'html')
        $moduleQuery = $this->db->query(
            "SELECT `module_id`, `name`, `setting`
             FROM `{$prefix}module`
             WHERE `code` = 'html'"
        );
        foreach ($moduleQuery->rows as $row) {
            $label = 'module:html#' . $row['module_id'] . ' (' . $row['name'] . ')';
            $sources[$label] = (string) $row['setting'];
        }

        // 3. Information pages assigned to this store
        $infoQuery = $this->db->query(
            "SELECT id.`information_id`, id.`title`, id.`description`
             FROM `{$prefix}information_description` id
             INNER JOIN `{$prefix}information_to_store` i2s ON i2s.`information_id` = id.`information_id`
             WHERE i2s.`store_id` = " . (int) $storeId
        );
        foreach ($infoQuery->rows as $row) {
            $label = 'information#' . $row['information_id'] . ' (' . $row['title'] . ')';
            $sources[$label] = (string) $row['description'];
        }

        // 4. Database theme overrides (`oc_theme`) for this store
        $themeQuery = $this->db->query(
            "SELECT `theme_id`, `theme`, `route`, `code`
             FROM `{$prefix}theme`
             WHERE `store_id` = " . (int) $storeId
        );
        foreach ($themeQuery->rows as $row) {
            $label = 'theme_override:' . $row['theme'] . '/' . $row['route'] . ' (#' . $row['theme_id'] . ')';
            $sources[$label] = (string) $row['code'];
        }

        // 5. Catalog Twig templates (footer/header/home)
        if (defined('DIR_CATALOG')) {
            $themeBase = rtrim((string) DIR_CATALOG, '/\\') . '/view/theme';
            if (is_dir($themeBase)) {
                $patterns = [
                    $themeBase . '/*/template/common/footer.twig',
                    $themeBase . '/*/template/common/header.twig',
                    $themeBase . '/*/template/common/home.twig',
                ];
                foreach ($patterns as $pattern) {
                    $files = glob($pattern);
                    if (!is_array($files)) {
                        continue;
                    }
                    foreach ($files as $file) {
                        if (is_file($file) && is_readable($file)) {
                            $content = @file_get_contents($file);
                            if (is_string($content)) {
                                $relative = str_replace((string) DIR_CATALOG, 'catalog/', $file);
                                $sources['template:' . $relative] = $content;
                            }
                        }
                    }
                }
            }
        }

        return $sources;
    }

    /**
     * @return list<array{order_status_id: int, name: string}>
     */
    public function getOrderStatuses(): array
    {
        $prefix = DB_PREFIX;
        $languageId = (int) $this->config->get('config_language_id');
        $query = $this->db->query(
            "SELECT `order_status_id`, `name`
             FROM `{$prefix}order_status`
             WHERE `language_id` = " . $languageId . "
             ORDER BY `name` ASC"
        );

        $rows = [];
        foreach ($query->rows as $row) {
            $rows[] = [
                'order_status_id' => (int) $row['order_status_id'],
                'name' => (string) $row['name'],
            ];
        }

        return $rows;
    }
}
