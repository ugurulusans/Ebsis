<?php

declare(strict_types=1);

/**
 * EBSIS tum proje PHP syntax (php -l), JSON sema ve ebsis-core test dogrulayicisi.
 * Calistirma: php scripts/validate-all.php
 */

$rootDir = dirname(__DIR__);
$errors = [];
$phpCount = 0;
$jsonCount = 0;

$scanDirs = [
    $rootDir . '/ebsis-core',
    $rootDir . '/updates',
    $rootDir . '/scripts',
];
if (is_dir($rootDir . '/platforms')) {
    $scanDirs[] = $rootDir . '/platforms';
}

echo "== 1. PHP Syntax Kontrolu (php -l) ==\n";
foreach ($scanDirs as $dir) {
    if (!is_dir($dir)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );

    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if ($file->isDir()) {
            continue;
        }
        $path = $file->getPathname();
        if (str_contains($path, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)) {
            continue;
        }

        $ext = strtolower($file->getExtension());
        if ($ext === 'php') {
            $phpCount++;
            $output = [];
            $code = 0;
            exec('php -l ' . escapeshellarg($path) . ' 2>&1', $output, $code);
            if ($code !== 0) {
                $errors[] = "PHP syntax hatasi ({$path}): " . implode(' ', $output);
                echo "[FAIL] {$path}\n";
            }
        } elseif ($ext === 'json') {
            $jsonCount++;
            $raw = file_get_contents($path);
            if ($raw === false) {
                $errors[] = "JSON okunamadi: {$path}";
                continue;
            }
            try {
                json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                $errors[] = "Gecersiz JSON ({$path}): " . $e->getMessage();
                echo "[FAIL] JSON {$path}\n";
            }
        }
    }
}

echo "Taranan PHP dosyasi : {$phpCount}\n";
echo "Taranan JSON dosyasi: {$jsonCount}\n\n";

echo "== 2. ebsis-core Birim Testleri ==\n";
$testScript = $rootDir . '/ebsis-core/tests/run.php';
if (is_file($testScript)) {
    $testOutput = [];
    $testCode = 0;
    exec('php ' . escapeshellarg($testScript) . ' 2>&1', $testOutput, $testCode);
    echo implode("\n", $testOutput) . "\n";
    if ($testCode !== 0) {
        $errors[] = 'ebsis-core/tests/run.php basarisiz oldu.';
    }
} else {
    $errors[] = 'ebsis-core/tests/run.php bulunamadi.';
}

echo "\n== SONUC ==\n";
if ($errors !== []) {
    foreach ($errors as $err) {
        fwrite(STDERR, "[ERROR] {$err}\n");
    }
    exit(1);
}

echo "Tum kontroller basariyla gecti.\n";
exit(0);
