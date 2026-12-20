<?php

declare(strict_types=1);

namespace Ebsis\Core\Services;

use Ebsis\Core\Contracts\ConfigStorageInterface;
use Ebsis\Core\Models\ChangeEvent;
use Ebsis\Core\Models\ComplianceAlert;
use Ebsis\Core\Models\ReminderItem;
use Ebsis\Core\Models\StoreContext;
use Ebsis\Core\Schema\CodeListLoader;

/**
 * ETBIS yasal bildirim takvimi (31 Mart yillik, aylik takip eden ay son gunu 24:00,
 * 30 gunluk degisiklik sureleri), "bildirildi" arsivi ve uyari ureticisi.
 */
final class ComplianceCalendar
{
    private const ARCHIVE_STORAGE_KEY = 'ebsis.submissions.archive';

    private CodeListLoader $codeListLoader;

    public function __construct(
        ?CodeListLoader $codeListLoader = null,
        private readonly ?ConfigStorageInterface $storage = null,
    ) {
        $this->codeListLoader = $codeListLoader ?? new CodeListLoader();
    }

    /**
     * Sınır ötesi e-ticaret yıllık bildirimi: rapor yılını takip eden yılın 31 Mart 23:59:59'u.
     */
    public function getAnnualCrossBorderDeadline(int $reportYear): \DateTimeImmutable
    {
        return new \DateTimeImmutable(sprintf('%04d-03-31 23:59:59', $reportYear + 1));
    }

    /**
     * Aylık CSV bildirimi (AHS / Altyapı): takip eden ayın son günü 23:59:59 (24:00).
     */
    public function getMonthlyCsvDeadline(int $periodYear, int $periodMonth): \DateTimeImmutable
    {
        if ($periodMonth < 1 || $periodMonth > 12) {
            throw new \InvalidArgumentException(sprintf('Gecersiz ay: %d (1-12 arasi olmalidir).', $periodMonth));
        }

        $firstOfPeriod = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $periodYear, $periodMonth));
        $followingMonth = $firstOfPeriod->modify('+1 month');

        return new \DateTimeImmutable($followingMonth->format('Y-m-t') . ' 23:59:59');
    }

    /**
     * Yapılandırma değişikliği son bildirim tarihi (+30 gün).
     */
    public function getChangeNotificationDeadline(\DateTimeImmutable $changeDate): \DateTimeImmutable
    {
        $config = $this->codeListLoader->getDeadlinesConfig();
        $days = (int) ($config['deadlines']['config_change_days'] ?? 30);

        return $changeDate->modify(sprintf('+%d days', $days));
    }

    /**
     * @param ChangeEvent[] $pendingChanges
     * @return ReminderItem[]
     */
    public function buildReminders(
        StoreContext $store,
        \DateTimeImmutable $now,
        array $pendingChanges = [],
        int $dueSoonThresholdDays = 15,
    ): array {
        $archive = $this->getSubmissionArchive($store->storeKey);
        $reminders = [];

        if ($store->requiresAnnualCrossBorderReport()) {
            $reportYear = ((int) $now->format('Y')) - 1;
            $dueAt = $this->getAnnualCrossBorderDeadline($reportYear);
            $id = sprintf('annual_cross_border:%s:%d', $store->storeKey, $reportYear);
            $reminders[] = $this->createReminderWithArchive(
                id: $id,
                storeKey: $store->storeKey,
                type: ReminderItem::TYPE_ANNUAL_CROSS_BORDER,
                title: sprintf('%d Yılı Sınır Ötesi E-Ticaret (E-İhracat) Bildirimi', $reportYear),
                periodLabel: (string) $reportYear,
                dueAt: $dueAt,
                now: $now,
                dueSoonThresholdDays: $dueSoonThresholdDays,
                archiveEntry: $archive[$id] ?? null,
            );
        }

        if ($store->requiresMonthlyCsvReport()) {
            $prevMonthDate = $now->modify('first day of previous month');
            $periodYear = (int) $prevMonthDate->format('Y');
            $periodMonth = (int) $prevMonthDate->format('m');
            $dueAt = $this->getMonthlyCsvDeadline($periodYear, $periodMonth);
            $periodLabel = sprintf('%04d-%02d', $periodYear, $periodMonth);
            $id = sprintf('monthly_csv:%s:%s', $store->storeKey, $periodLabel);

            $reminders[] = $this->createReminderWithArchive(
                id: $id,
                storeKey: $store->storeKey,
                type: ReminderItem::TYPE_MONTHLY_CSV,
                title: sprintf('%s Dönemi Aylık ETBİS CSV Bildirimi', $periodLabel),
                periodLabel: $periodLabel,
                dueAt: $dueAt,
                now: $now,
                dueSoonThresholdDays: $dueSoonThresholdDays,
                archiveEntry: $archive[$id] ?? null,
            );
        }

        foreach ($pendingChanges as $change) {
            if ($change->storeKey !== $store->storeKey) {
                continue;
            }
            $id = sprintf('config_change:%s:%s:%s', $store->storeKey, $change->field, $change->detectedAt->format('Ymd'));
            $reminders[] = $this->createReminderWithArchive(
                id: $id,
                storeKey: $store->storeKey,
                type: ReminderItem::TYPE_CONFIG_CHANGE,
                title: sprintf('ETBİS Bilgi Güncellemesi (%s)', $change->field),
                periodLabel: $change->detectedAt->format('Y-m-d'),
                dueAt: $change->dueAt,
                now: $now,
                dueSoonThresholdDays: $dueSoonThresholdDays,
                archiveEntry: $archive[$id] ?? null,
            );
        }

        return $reminders;
    }

    /**
     * @param ChangeEvent[] $pendingChanges
     * @return ComplianceAlert[]
     */
    public function buildAlerts(
        StoreContext $store,
        \DateTimeImmutable $now,
        array $pendingChanges = [],
    ): array {
        $alerts = [];

        if (trim($store->vknTckn) === '') {
            $alerts[] = new ComplianceAlert(
                code: 'MISSING_VKN_TCKN',
                storeKey: $store->storeKey,
                level: ComplianceAlert::LEVEL_ERROR,
                title: 'VKN/TCKN Eksik',
                message: sprintf('"%s" mağazası için VKN veya TCKN tanımlı değil.', $store->name),
            );
        }

        if (trim($store->kep) === '') {
            $alerts[] = new ComplianceAlert(
                code: 'MISSING_KEP',
                storeKey: $store->storeKey,
                level: ComplianceAlert::LEVEL_WARNING,
                title: 'KEP Adresi Eksik',
                message: sprintf('"%s" mağazası için KEP adresi tanımlı değil; ETBİS kayıt güncellemesi için gereklidir.', $store->name),
            );
        }

        $penalty = $this->getPenaltyReference((int) $now->format('Y'));
        foreach ($this->buildReminders($store, $now, $pendingChanges) as $reminder) {
            if ($reminder->status === ReminderItem::STATUS_OVERDUE) {
                $alerts[] = new ComplianceAlert(
                    code: 'DEADLINE_OVERDUE',
                    storeKey: $store->storeKey,
                    level: ComplianceAlert::LEVEL_ERROR,
                    title: 'Süresi Geçmiş ETBİS Bildirimi',
                    message: sprintf(
                        '%s için son tarih (%s) geçti.',
                        $reminder->title,
                        $reminder->dueAt->format('Y-m-d H:i')
                    ),
                    dueAt: $reminder->dueAt,
                    context: ['reminder_id' => $reminder->id, 'penalty_reference' => $penalty],
                );
            } elseif ($reminder->status === ReminderItem::STATUS_DUE_SOON) {
                $alerts[] = new ComplianceAlert(
                    code: 'DEADLINE_DUE_SOON',
                    storeKey: $store->storeKey,
                    level: ComplianceAlert::LEVEL_WARNING,
                    title: 'Yaklaşan ETBİS Bildirimi',
                    message: sprintf(
                        '%s için son tarih yaklaşıyor (%s).',
                        $reminder->title,
                        $reminder->dueAt->format('Y-m-d H:i')
                    ),
                    dueAt: $reminder->dueAt,
                    context: ['reminder_id' => $reminder->id, 'penalty_reference' => $penalty],
                );
            }
        }

        return $alerts;
    }

    /**
     * Bir bildirimi SHA-256 ozet degeriyle "bildirildi" olarak arsivler.
     *
     * @return array{reminder_id: string, store_key: string, submitted_at: string, sha256: string, note: string}
     */
    public function markSubmitted(
        string $storeKey,
        string $reminderId,
        string $payloadForHash,
        string $note = '',
        ?\DateTimeImmutable $submittedAt = null,
    ): array {
        if ($this->storage === null) {
            throw new \RuntimeException('markSubmitted() icin ConfigStorageInterface gereklidir.');
        }

        $timestamp = ($submittedAt ?? new \DateTimeImmutable('now'))->format(\DateTimeInterface::ATOM);
        $entry = [
            'reminder_id' => $reminderId,
            'store_key' => $storeKey,
            'submitted_at' => $timestamp,
            'sha256' => hash('sha256', $payloadForHash),
            'note' => $note,
        ];

        $archive = $this->getSubmissionArchive($storeKey);
        $archive[$reminderId] = $entry;
        $this->storage->set($storeKey, self::ARCHIVE_STORAGE_KEY, $archive);

        return $entry;
    }

    /**
     * @return array<string, array{reminder_id: string, store_key: string, submitted_at: string, sha256: string, note: string}>
     */
    public function getSubmissionArchive(string $storeKey): array
    {
        if ($this->storage === null) {
            return [];
        }

        $raw = $this->storage->get($storeKey, self::ARCHIVE_STORAGE_KEY, []);

        return is_array($raw) ? $raw : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getPenaltyReference(int $year): array
    {
        $config = $this->codeListLoader->getDeadlinesConfig();
        $penalties = (array) ($config['penalties_reference_try'] ?? []);

        $yearKey = (string) $year;
        if (isset($penalties[$yearKey]) && is_array($penalties[$yearKey])) {
            return $penalties[$yearKey];
        }

        if ($penalties !== []) {
            krsort($penalties);
            $latest = reset($penalties);
            if (is_array($latest)) {
                return $latest;
            }
        }

        return [];
    }

    /**
     * @param array{submitted_at?: string, sha256?: string}|null $archiveEntry
     */
    private function createReminderWithArchive(
        string $id,
        string $storeKey,
        string $type,
        string $title,
        string $periodLabel,
        \DateTimeImmutable $dueAt,
        \DateTimeImmutable $now,
        int $dueSoonThresholdDays,
        ?array $archiveEntry,
    ): ReminderItem {
        if ($archiveEntry !== null && isset($archiveEntry['submitted_at'])) {
            return new ReminderItem(
                id: $id,
                storeKey: $storeKey,
                type: $type,
                title: $title,
                periodLabel: $periodLabel,
                dueAt: $dueAt,
                status: ReminderItem::STATUS_SUBMITTED,
                submittedAt: new \DateTimeImmutable((string) $archiveEntry['submitted_at']),
                archiveHash: isset($archiveEntry['sha256']) ? (string) $archiveEntry['sha256'] : null,
            );
        }

        if ($now > $dueAt) {
            $status = ReminderItem::STATUS_OVERDUE;
        } else {
            $daysRemaining = (int) $now->diff($dueAt)->format('%r%a');
            $status = $daysRemaining <= $dueSoonThresholdDays
                ? ReminderItem::STATUS_DUE_SOON
                : ReminderItem::STATUS_UPCOMING;
        }

        return new ReminderItem(
            id: $id,
            storeKey: $storeKey,
            type: $type,
            title: $title,
            periodLabel: $periodLabel,
            dueAt: $dueAt,
            status: $status,
        );
    }
}
