<?php

declare(strict_types=1);

namespace Ebsis\Core\Services;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Models\ChangeEvent;
use Ebsis\Core\Models\ConfigSnapshot;
use Ebsis\Core\Models\StoreContext;

/**
 * Magaza bazli ConfigSnapshot karsilastirmasi yaparak KEP, odeme, kargo, alan adi,
 * altyapi vb. degisiklikler icin 30 gunluk ETBIS bildirim surelerini hesaplar.
 */
final class ChangeDetector
{
    /** @var array<string, array{label: string, severity: string}> */
    private const TRACKED_SCALAR_FIELDS = [
        'domain' => ['label' => 'Alan Adı', 'severity' => ChangeEvent::SEVERITY_CRITICAL],
        'vknTckn' => ['label' => 'VKN / TCKN', 'severity' => ChangeEvent::SEVERITY_CRITICAL],
        'mersis' => ['label' => 'MERSİS Numarası', 'severity' => ChangeEvent::SEVERITY_WARNING],
        'kep' => ['label' => 'KEP Adresi', 'severity' => ChangeEvent::SEVERITY_CRITICAL],
        'role' => ['label' => 'ETBİS Rolü', 'severity' => ChangeEvent::SEVERITY_CRITICAL],
        'infrastructureProvider' => ['label' => 'Altyapı Sağlayıcı', 'severity' => ChangeEvent::SEVERITY_WARNING],
    ];

    /** @var array<string, array{label: string, severity: string}> */
    private const TRACKED_LIST_FIELDS = [
        'paymentProviders' => ['label' => 'Ödeme Kuruluşları / Yöntemleri', 'severity' => ChangeEvent::SEVERITY_WARNING],
        'carriers' => ['label' => 'Kargo / Lojistik İşletmeleri', 'severity' => ChangeEvent::SEVERITY_WARNING],
        'mobileApps' => ['label' => 'Mobil Uygulamalar', 'severity' => ChangeEvent::SEVERITY_WARNING],
    ];

    public function __construct(
        private readonly ?ConfigStorageInterface $storage = null,
        private readonly int $notificationWindowDays = 30,
    ) {
    }

    /**
     * Iki snapshot arasindaki ETBIS'e tabi degisiklikleri dondurur.
     *
     * @return ChangeEvent[]
     */
    public function detectChanges(
        ?ConfigSnapshot $previous,
        ConfigSnapshot $current,
        ?\DateTimeImmutable $detectedAt = null,
    ): array {
        if ($previous === null) {
            return [];
        }

        if ($previous->storeKey !== $current->storeKey) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Farkli magazalara ait snapshotlar karsilastirilamaz ("%s" vs "%s").',
                    $previous->storeKey,
                    $current->storeKey
                )
            );
        }

        $now = $detectedAt ?? $current->capturedAt;
        $dueAt = $now->modify(sprintf('+%d days', $this->notificationWindowDays));
        $events = [];

        foreach (self::TRACKED_SCALAR_FIELDS as $property => $meta) {
            $oldVal = trim((string) $previous->{$property});
            $newVal = trim((string) $current->{$property});

            if ($oldVal !== $newVal) {
                $events[] = new ChangeEvent(
                    storeKey: $current->storeKey,
                    field: $this->toSnakeCase($property),
                    previousValue: $oldVal,
                    currentValue: $newVal,
                    detectedAt: $now,
                    dueAt: $dueAt,
                    severity: $meta['severity'],
                    description: sprintf(
                        '%s bilgisi degisti ("%s" -> "%s"). Degisikligin %d gun icinde (%s tarihine kadar) ETBIS uzerinden guncellenmesi gerekir.',
                        $meta['label'],
                        $oldVal !== '' ? $oldVal : '(bos)',
                        $newVal !== '' ? $newVal : '(bos)',
                        $this->notificationWindowDays,
                        $dueAt->format('Y-m-d')
                    ),
                );
            }
        }

        foreach (self::TRACKED_LIST_FIELDS as $property => $meta) {
            $oldList = $this->normalizeList((array) $previous->{$property});
            $newList = $this->normalizeList((array) $current->{$property});

            if ($oldList !== $newList) {
                $added = array_values(array_diff($newList, $oldList));
                $removed = array_values(array_diff($oldList, $newList));

                $events[] = new ChangeEvent(
                    storeKey: $current->storeKey,
                    field: $this->toSnakeCase($property),
                    previousValue: $oldList,
                    currentValue: $newList,
                    detectedAt: $now,
                    dueAt: $dueAt,
                    severity: $meta['severity'],
                    description: sprintf(
                        '%s listesi degisti (eklenen: [%s], cikarilan: [%s]). %d gun icinde (%s tarihine kadar) ETBIS guncellemesi gerekir.',
                        $meta['label'],
                        implode(', ', $added),
                        implode(', ', $removed),
                        $this->notificationWindowDays,
                        $dueAt->format('Y-m-d')
                    ),
                );
            }
        }

        return $events;
    }

    /**
     * Depodaki son snapshot ile magazanin guncel durumunu kiyaslar.
     *
     * @return ChangeEvent[]
     */
    public function detectForStore(
        StoreContext $store,
        ?\DateTimeImmutable $detectedAt = null,
        bool $persistSnapshot = false,
    ): array {
        if ($this->storage === null) {
            throw new \RuntimeException('detectForStore() icin ConfigStorageInterface gereklidir.');
        }

        $now = $detectedAt ?? new \DateTimeImmutable('now');
        $previous = $this->storage->getLatestSnapshot($store->storeKey);
        $current = ConfigSnapshot::fromStoreContext($store, $now);

        $events = $this->detectChanges($previous, $current, $now);

        if ($persistSnapshot && ($previous === null || $events !== [])) {
            $this->storage->saveSnapshot($current);
        }

        return $events;
    }

    /**
     * @param array<mixed> $items
     * @return string[]
     */
    private function normalizeList(array $items): array
    {
        $normalized = [];
        foreach ($items as $item) {
            $trimmed = trim((string) $item);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }
        $normalized = array_values(array_unique($normalized));
        sort($normalized);

        return $normalized;
    }

    private function toSnakeCase(string $camel): string
    {
        return strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $camel));
    }
}
