<?php

declare(strict_types=1);

namespace Ebsis\Core\Support;

/**
 * KVKK uyumu icin log ve hata raporlarinda kisisel veri (PII) maskeleme yardimcisi.
 */
final class PiiMasker
{
    /** @var string[] */
    private const SENSITIVE_KEYS = [
        'tckn',
        'vkn',
        'vkn_tckn',
        'email',
        'e_posta',
        'phone',
        'telefon',
        'address',
        'adres',
        'full_name',
        'customer_name',
        'iban',
    ];

    public static function maskVknTckn(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        $len = strlen($digits);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return substr($digits, 0, 2) . str_repeat('*', $len - 4) . substr($digits, -2);
    }

    public static function maskEmail(string $email): string
    {
        $trimmed = trim($email);
        $parts = explode('@', $trimmed, 2);
        if (count($parts) !== 2) {
            return '***';
        }

        [$local, $domain] = $parts;
        $visible = strlen($local) > 2 ? substr($local, 0, 2) : substr($local, 0, 1);

        return $visible . '***@' . $domain;
    }

    public static function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $len = strlen($digits);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return str_repeat('*', $len - 4) . substr($digits, -4);
    }

    public static function maskGeneric(string $value): string
    {
        $trimmed = trim($value);
        $len = strlen($trimmed);
        if ($len <= 2) {
            return str_repeat('*', $len);
        }

        return substr($trimmed, 0, 1) . str_repeat('*', $len - 2) . substr($trimmed, -1);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function sanitizeArray(array $payload): array
    {
        $sanitized = [];
        foreach ($payload as $key => $value) {
            $lowerKey = strtolower((string) $key);
            if (is_array($value)) {
                $sanitized[$key] = self::sanitizeArray($value);
                continue;
            }

            if (!is_string($value) && !is_int($value)) {
                $sanitized[$key] = $value;
                continue;
            }

            $strVal = (string) $value;
            if (!in_array($lowerKey, self::SENSITIVE_KEYS, true)) {
                $sanitized[$key] = $value;
                continue;
            }

            if (str_contains($lowerKey, 'email') || str_contains($lowerKey, 'posta')) {
                $sanitized[$key] = self::maskEmail($strVal);
            } elseif (str_contains($lowerKey, 'phone') || str_contains($lowerKey, 'telefon')) {
                $sanitized[$key] = self::maskPhone($strVal);
            } elseif (str_contains($lowerKey, 'vkn') || str_contains($lowerKey, 'tckn')) {
                $sanitized[$key] = self::maskVknTckn($strVal);
            } else {
                $sanitized[$key] = self::maskGeneric($strVal);
            }
        }

        return $sanitized;
    }
}
