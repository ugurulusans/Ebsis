<?php

declare(strict_types=1);

namespace Ebsis\Core\Updater;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Support\SemVer;

/**
 * Idempotent, SemVer sirali ve geriye alinabilir (rollback destekli) surum gecis calistiricisi.
 */
final class MigrationRunner
{
    public const STORAGE_SCOPE = '__global__';
    public const APPLIED_KEY = 'ebsis.migrations.applied';

    /** @var MigrationInterface[] */
    private array $migrations = [];

    /**
     * @param MigrationInterface[] $migrations
     */
    public function __construct(
        private readonly ConfigStorageInterface $storage,
        array $migrations = [],
    ) {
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
     *
     * @return string[]
     */
    public function migrate(?string $targetVersion = null, ?\DateTimeImmutable $now = null): array
    {
        $applied = $this->getAppliedMigrations();
        $executedIds = [];
        $timestamp = ($now ?? new \DateTimeImmutable('now'))->format(\DateTimeInterface::ATOM);

        foreach ($this->getPendingMigrations($targetVersion) as $migration) {
            $migration->up($this->storage);
            $applied[$migration->getId()] = [
                'id' => $migration->getId(),
                'version' => $migration->getVersion(),
                'description' => $migration->getDescription(),
                'applied_at' => $timestamp,
            ];
            $this->storage->set(self::STORAGE_SCOPE, self::APPLIED_KEY, $applied);
            $executedIds[] = $migration->getId();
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

        $this->migrations[$lastId]->down($this->storage);
        unset($applied[$lastId]);
        $this->storage->set(self::STORAGE_SCOPE, self::APPLIED_KEY, $applied);

        return $lastId;
    }
}
