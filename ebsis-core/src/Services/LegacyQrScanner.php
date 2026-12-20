<?php

declare(strict_types=1);

namespace Ebsis\Core\Services;

use Ebsis\Core\Models\LegacyQrFinding;

/**
 * Agustos/Eylul 2025 itibariyla Ticaret Bakanligi tarafindan kaldirilan eski ETBIS
 * karekod script, gorsel ve yonlendirme kalintilarini tespit eden temizlik yardimcisi.
 */
final class LegacyQrScanner
{
    private const DEFAULT_RECOMMENDATION = 'ETBİS karekod uygulaması Ağustos/Eylül 2025 itibarıyla Ticaret Bakanlığı tarafından sonlandırılmıştır ve eski bağlantılar çalışmamaktadır. Bu blok/görsel/script kalıntısını temanızdan veya footer alanından güvenle kaldırabilirsiniz (ETBİS kayıt ve bildirim yükümlülüğünüz devam eder).';

    /** @var array<string, string> */
    private const PATTERNS = [
        LegacyQrFinding::TYPE_SCRIPT => '/<script\b[^>]*?(etbis\.(eticaret|ticaret)\.gov\.tr|etbis[-_]?qr|etbis\.js)[^>]*>.*?<\/script>|<script\b[^>]*?(etbis\.(eticaret|ticaret)\.gov\.tr|etbis[-_]?qr|etbis\.js)[^>]*>/is',
        LegacyQrFinding::TYPE_LINK => '/<a\b[^>]*?href\s*=\s*["\'][^"\']*?(etbis\.(eticaret|ticaret)\.gov\.tr|eticaret\.gov\.tr\/siteprofil)[^"\']*?["\'][^>]*>/i',
        LegacyQrFinding::TYPE_IMAGE => '/<img\b[^>]*?(etbis[-_]?qr|etbis\.(png|jpe?g|svg|webp)|alt\s*=\s*["\'][^"\']*etbis[^"\']*["\'])[^>]*>/i',
        LegacyQrFinding::TYPE_CONTAINER => '/<div\b[^>]*?(id\s*=\s*["\']ETBIS["\']|class\s*=\s*["\'][^"\']*etbis[-_]?qr[^"\']*["\']|data-etbis)[^>]*>/i',
    ];

    /**
     * @return LegacyQrFinding[]
     */
    public function scanHtml(string $html, string $source = 'inline'): array
    {
        $findings = [];
        if (trim($html) === '') {
            return [];
        }

        foreach (self::PATTERNS as $type => $regex) {
            if (preg_match_all($regex, $html, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as $match) {
                    $snippet = trim((string) $match[0]);
                    $offset = (int) $match[1];
                    $lineNumber = substr_count(substr($html, 0, $offset), "\n") + 1;

                    if (strlen($snippet) > 220) {
                        $snippet = substr($snippet, 0, 217) . '...';
                    }

                    $findings[] = new LegacyQrFinding(
                        source: $source,
                        type: $type,
                        matchedSnippet: $snippet,
                        lineNumber: $lineNumber,
                        recommendation: self::DEFAULT_RECOMMENDATION,
                    );
                }
            }
        }

        usort($findings, static fn (LegacyQrFinding $a, LegacyQrFinding $b): int => $a->lineNumber <=> $b->lineNumber);

        return $findings;
    }

    /**
     * @param string[] $filePaths
     * @return LegacyQrFinding[]
     */
    public function scanFiles(array $filePaths): array
    {
        $all = [];
        foreach ($filePaths as $path) {
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            $contents = file_get_contents($path);
            if ($contents === false) {
                continue;
            }
            foreach ($this->scanHtml($contents, $path) as $finding) {
                $all[] = $finding;
            }
        }

        return $all;
    }

    /**
     * Verilen HTML icinde eski ETBIS karekod kalintisi olup olmadigini hizlica kontrol eder.
     */
    public function hasLegacyQrArtifacts(string $html): bool
    {
        return count($this->scanHtml($html)) > 0;
    }
}
