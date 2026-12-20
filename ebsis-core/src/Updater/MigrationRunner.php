<?php

declare(strict_types=1);

namespace Ebsis\Core\Updater;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Support\SemVer;

/**
 * Idempotent, SemVer sirali ve geriye alinabilir (rollback destekli) surum gecis calistiricisi.
 *
 * Atomiklik ve Kismi Yazim (Partial Write) Notu:
 * - ConfigStorageInterface veritabani (PDO / mysqli / WPDB) tabanli bir adaptorse, basarisiz bir
 *   `up()` cagrisindan sonra kismi yazim kalmamasi icin kurucuda istege bagli `$transactionExecutor`
 *   verilebilir (ornek: `fn(callable $fn) => $pdo->beginTransaction(); ... $pdo->commit();`).
 * - Transaction sarmalayici verilmediginde migration `up()` metodu idempotent yazilmalidir;
 *   hata durumunda migration uygulandi olarak ISARETLENMEZ ve ayrintili hata firlatilir.
 */
final class MigrationRunner
{
    public const STORAGE_SCOPE = '__global__';
    public const APPLIED_KEY = 'ebsis.migrations.applied';

    /** @var MigrationInterface[] */
    private array $migrations = [];

    /** @var (callable(callable(): void): void)|null */
    private $transactionExecutor;

    /**
     * @param MigrationInterface[]                    $migrations
     * @param (callable(callable(): void): void)|null $transactionExecutor PDO/DB transaction sarmalayicisi (opsiyonel)
     */
    public function __construct(
        private readonly ConfigStorageInterface $storage,
        array $migrations = [],
        ?callable $transactionExecutor = null,
    ) {
        $this->transactionExecutor = $transactionExecutor;
        foreach ($migrations as $migration) {
            $this->register($migration);
        }
    }

    public function register(MigrationInterface $migration): void
    {
        $this->migrations[$migration->getId()] = $migration;
    }

    /**
     * @return array<string, array{id: string, version: string, description: string, applied_at: string}>
     */
    public function getAppliedMigrations(): array
    {
        $raw = $this->storage->get(self::STORAGE_SCOPE, self::APPLIED_KEY, []);

        return is_array($raw) ? $raw : [];
    }

    /**
     * @return MigrationInterface[]
     */
    public function getPendingMigrations(?string $targetVersion = null): array
    {
        $applied = $this->getAppliedMigrations();
        $pending = [];

        foreach ($this->migrations as $migration) {
            if (isset($applied[$migration->getId()])) {
                continue;
            }
            if ($targetVersion !== null && SemVer::compare($migration->getVersion(), $targetVersion) > 0) {
                continue;
            }
            $pending[] = $migration;
        }

        usort($pending, static function (MigrationInterface $a, MigrationInterface $b): int {
            $cmp = SemVer::compare($a->getVersion(), $b->getVersion());

            return $cmp !== 0 ? $cmp : strcmp($a->getId(), $b->getId());
        });

        return $pending;
    }

    /**
     * Bekleyen gecisleri sirayla uygular ve uygulanan gecis ID listesini dondurur.
     * Bir migration `up()` sirasinda hata verirse uygulandi olarak kaydedilmez,
     * varsa transaction geri alinir ve hangi migration'in hangi adimda basarisiz
     * oldugunu acikca bildiren RuntimeException firlatilir.
     *
     * @return string[]
     */
    public function migrate(?string $targetVersion = null, ?\DateTimeImmutable $now = null): array
    {
        $applied = $this->getAppliedMigrations();
        $executedIds = [];
        $timestamp = ($now ?? new \DateTimeImmutable('now'))->format(\DateTimeInterface::ATOM);

        foreach ($this->getPendingMigrations($targetVersion) as $migration) {
            $migrationId = $migration->getId();
            $migrationVersion = $migration->getVersion();

            try {
                $step = function () use ($migration, &$applied, $migrationId, $migrationVersion, $timestamp): void {
                    $migration->up($this->storage);
                    $nextApplied = $applied;
                    $nextApplied[$migrationId] = [
                        'id' => $migrationId,
                        'version' => $migrationVersion,
                        'description' => $migration->getDescription(),
                        'applied_at' => $timestamp,
                    ];
                    $this->storage->set(self::STORAGE_SCOPE, self::APPLIED_KEY, $nextApplied);
                    $applied = $nextApplied;
                };

                if ($this->transactionExecutor !== null) {
                    ($this->transactionExecutor)($step);
                } else {
                    $step();
                }

                $executedIds[] = $migrationId;
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    sprintf(
                        'Migration basarisiz oldu [id=%s, version=%s]. Onceki basarili gecis sayisi=%d. Kismi yazim riskine karsi veritabani durumu kontrol edilmelidir. Neden: %s',
                        $migrationId,
                        $migrationVersion,
                        count($executedIds),
                        $e->getMessage()
                    ),
                    0,
                    $e
                );
            }
        }

        return $executedIds;
    }

    /**
     * En son uygulanan gecisi geri alir.
     */
    public function rollbackLast(): ?string
    {
        $applied = $this->getAppliedMigrations();
        if ($applied === []) {
            return null;
        }

        $ids = array_keys($applied);
        $lastId = end($ids);
        if (!is_string($lastId) || !isset($this->migrations[$lastId])) {
            throw new \RuntimeException(sprintf('Geri alinacak migration sinifi kayitli degil: %s', (string) $lastId));
        }

        $migration = $this->migrations[$lastId];

        try {
            $step = function () use ($migration, &$applied, $lastId): void {
                $migration->down($this->storage);
                $nextApplied = $applied;
                unset($nextApplied[$lastId]);
                $this->storage->set(self::STORAGE_SCOPE, self::APPLIED_KEY, $nextApplied);
                $applied = $nextApplied;
            };

            if ($this->transactionExecutor !== null) {
                ($this->transactionExecutor)($step);
            } else {
                $step();
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                sprintf('Migration rollback basarisiz oldu [id=%s]: %s', $lastId, $e->getMessage()),
                0,
                $e
            );
        }

        return $lastId;
    }
}
