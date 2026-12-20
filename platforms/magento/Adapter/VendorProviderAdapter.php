<?php

declare(strict_types=1);

namespace Ebsis\Compliance\Adapter;

use DateTimeImmutable;
use DateTimeZone;
use Ebsis\Core\Contracts\VendorProviderInterface;
use Ebsis\Core\Models\VendorSummaryRecord;
use Psr\Log\LoggerInterface;

/**
 * Extensible multi-vendor adapter for AHS (Araci Hizmet Saglayici / Marketplace) reporting.
 *
 * Magento 2 Core does not ship a native multi-vendor seller ledger. Third-party marketplace
 * integrations (e.g., Webkul, CedCommerce, Mirakl, custom ERP bridges) can inject one or more
 * custom VendorProviderInterface implementations into the `$delegates` pool via `etc/di.xml`.
 *
 * Missing delegates or runtime delegate errors are never silently discarded: the latest
 * status and plain Turkish user-facing message are stored and surfaced on the Admin Dashboard.
 */
class VendorProviderAdapter implements VendorProviderInterface
{
    private const STATUS_STORAGE_KEY = 'vendor_provider_status';

    /** @var array<string, mixed>|null */
    private ?array $lastStatus = null;

    /**
     * @param array<string, VendorProviderInterface> $delegates Optional DI-injected marketplace provider delegates
     */
    public function __construct(
        private readonly ConfigStorageAdapter $configStorageAdapter,
        private readonly LoggerInterface $logger,
        private readonly array $delegates = []
    ) {
    }

    public function hasDelegates(): bool
    {
        return $this->getDelegateNames() !== [];
    }

    /**
     * @return string[]
     */
    public function getDelegateNames(): array
    {
        $names = [];
        foreach ($this->delegates as $name => $delegate) {
            if ($delegate instanceof VendorProviderInterface) {
                $names[] = (string) $name;
            }
        }
        return $names;
    }

    /**
     * Returns the last recorded AHS vendor provider status (or live configuration warning if none recorded yet).
     *
     * @return array{
     *     status: string,
     *     message: string,
     *     store_key: ?string,
     *     delegate_count: int,
     *     delegates: string[],
     *     errors: string[],
     *     updated_at: string
     * }
     */
    public function getLastStatus(): array
    {
        if ($this->lastStatus !== null) {
            return $this->lastStatus;
        }

        $stored = $this->configStorageAdapter->get(
            StoreContextResolver::KEY_DEFAULT,
            self::STATUS_STORAGE_KEY,
            null
        );
        if (is_array($stored) && isset($stored['status'], $stored['message'])) {
            $this->lastStatus = $stored;
            return $stored;
        }

        $delegateNames = $this->getDelegateNames();
        if ($delegateNames === []) {
            return [
                'status' => 'warning',
                'message' => 'Çok satıcılı pazaryeri (AHS) veri sağlayıcısı henüz bağlı değil. Magento 2 çekirdeğinde satıcı defteri bulunmadığından, AHS aylık satıcı CSV raporu şu an boş dönem (yalnızca başlık satırı) olarak üretilir. Pazaryeri eklentinizi etc/di.xml üzerinden VendorProviderAdapter::$delegates içine bağlayın.',
                'store_key' => null,
                'delegate_count' => 0,
                'delegates' => [],
                'errors' => [],
                'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
            ];
        }

        return [
            'status' => 'ok',
            'message' => sprintf(
                'AHS pazaryeri veri sağlayıcısı hazır (%d bağlı kaynak: %s).',
                count($delegateNames),
                implode(', ', $delegateNames)
            ),
            'store_key' => null,
            'delegate_count' => count($delegateNames),
            'delegates' => $delegateNames,
            'errors' => [],
            'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * @return VendorSummaryRecord[]
     */
    public function getVendors(string $storeKey, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $delegateNames = $this->getDelegateNames();

        if ($delegateNames === []) {
            $message = sprintf(
                'Mağaza "%s" için çok satıcılı pazaryeri (AHS) veri sağlayıcısı bağlı değil. Satıcı verisi alınamadı; rapor yalnızca başlık satırıyla üretildi.',
                $storeKey
            );
            $this->logger->warning('Ebsis_Compliance: ' . $message);
            $this->recordStatus('warning', $message, $storeKey, 0, [], []);
            return [];
        }

        $aggregated = [];
        $errors = [];

        foreach ($this->delegates as $delegateName => $delegate) {
            if (!$delegate instanceof VendorProviderInterface) {
                $errorMsg = sprintf(
                    'Pazaryeri veri sağlayıcı "%s" geçerli VendorProviderInterface uygulamıyor.',
                    (string) $delegateName
                );
                $errors[] = $errorMsg;
                $this->logger->error('Ebsis_Compliance: ' . $errorMsg);
                continue;
            }

            try {
                foreach ($delegate->getVendors($storeKey, $from, $to) as $record) {
                    if ($record instanceof VendorSummaryRecord) {
                        $aggregated[] = $record;
                    }
                }
            } catch (\Throwable $e) {
                $errorMsg = sprintf(
                    'Pazaryeri veri sağlayıcı "%s" çalışırken hata verdi: %s',
                    (string) $delegateName,
                    $e->getMessage()
                );
                $errors[] = $errorMsg;
                $this->logger->error(
                    sprintf(
                        'Ebsis_Compliance: Vendor delegate "%s" failed for store "%s": %s',
                        (string) $delegateName,
                        $storeKey,
                        $e->getMessage()
                    )
                );
            }
        }

        if ($errors !== []) {
            $message = sprintf(
                'AHS satıcı verisi alınırken %d sağlayıcı hatası oluştu (mağaza: %s). Lütfen pazaryeri entegrasyonunuzu ve logları kontrol edin.',
                count($errors),
                $storeKey
            );
            $this->recordStatus('error', $message, $storeKey, count($delegateNames), $delegateNames, $errors);
        } else {
            $message = sprintf(
                'AHS satıcı verileri başarıyla okundu (%d satıcı kaydı, mağaza: %s).',
                count($aggregated),
                $storeKey
            );
            $this->recordStatus('ok', $message, $storeKey, count($delegateNames), $delegateNames, []);
        }

        return $aggregated;
    }

    /**
     * @param string[] $delegateNames
     * @param string[] $errors
     */
    private function recordStatus(
        string $status,
        string $message,
        string $storeKey,
        int $delegateCount,
        array $delegateNames,
        array $errors
    ): void {
        $payload = [
            'status' => $status,
            'message' => $message,
            'store_key' => $storeKey,
            'delegate_count' => $delegateCount,
            'delegates' => $delegateNames,
            'errors' => $errors,
            'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
        ];

        $this->lastStatus = $payload;

        try {
            $this->configStorageAdapter->set(
                StoreContextResolver::KEY_DEFAULT,
                self::STATUS_STORAGE_KEY,
                $payload
            );
        } catch (\Throwable $e) {
            $this->logger->debug('Ebsis_Compliance: Could not persist vendor_provider_status: ' . $e->getMessage());
        }
    }
}
