<?php

declare(strict_types=1);

namespace Ebsis\OpenCart4;

/**
 * Bootstrapper for EBSIS ETBIS Compliance on OpenCart 4.x.
 *
 * Resolution order for ebsis/core:
 * 1. Composer vendor autoloader (DIR_STORAGE/vendor, extension vendor, or monorepo root)
 * 2. Fallback ebsis-core/src/autoload.php
 * 3. Internal PSR-4 autoloader for Ebsis\OpenCart4\*
 */
final class Bootstrap
{
    public const MODULE_VERSION = '0.1.0';
    public const EXTENSION_CODE = 'ebsis_compliance';

    private static bool $initialized = false;
    private static ?string $coreLoadError = null;
    private static ?string $coreLoadDiagnostics = null;
    private static ?string $coreSourcePath = null;

    public static function init(): bool
    {
        if (self::$initialized) {
            return self::isCoreAvailable();
        }

        self::registerLocalAutoloader();
        self::loadCore();

        self::$initialized = true;

        return self::isCoreAvailable();
    }

    /**
     * Returns the correct OpenCart 4.x route action separator:
     * - OpenCart 4.0.0.0 - 4.0.1.x uses `|` (pipe)
     * - OpenCart 4.0.2.0+ and 4.1.x uses `.` (dot)
     */
    public static function routeSeparator(): string
    {
        if (defined('VERSION') && version_compare((string) VERSION, '4.0.2.0', '<')) {
            return '|';
        }

        return '.';
    }

    public static function actionRoute(string $method): string
    {
        return 'extension/ebsis_compliance/module/ebsis_compliance' . self::routeSeparator() . $method;
    }

    public static function isCoreAvailable(): bool
    {
        return interface_exists(\Ebsis\Core\Contracts\StoreRepositoryInterface::class);
    }

    public static function getCoreLoadError(): ?string
    {
        return self::$coreLoadError;
    }

    public static function getCoreLoadDiagnostics(): ?string
    {
        return self::$coreLoadDiagnostics;
    }

    public static function getCoreSourcePath(): ?string
    {
        return self::$coreSourcePath;
    }

    public static function getCoreVersion(): string
    {
        if (defined('EBSIS_CORE_VERSION')) {
            return (string) constant('EBSIS_CORE_VERSION');
        }

        if (class_exists(\Composer\InstalledVersions::class)) {
            try {
                if (\Composer\InstalledVersions::isInstalled('ebsis/core')) {
                    return (string) (\Composer\InstalledVersions::getPrettyVersion('ebsis/core') ?? '0.1.0');
                }
            } catch (\Throwable) {
                // Fall back to default core contract version.
            }
        }

        return '0.1.0';
    }

    /**
     * Instantiates an ebsis-core model cleanly via fromArray() or constructor parameter reflection.
     *
     * @param class-string $className
     * @param array<string, mixed> $data
     */
    public static function hydrateModel(string $className, array $data): object
    {
        if (!class_exists($className)) {
            throw new \RuntimeException(sprintf('Required ebsis-core model class "%s" is not loaded.', $className));
        }

        if (method_exists($className, 'fromArray')) {
            $instance = $className::fromArray($data);
            if (is_object($instance)) {
                return $instance;
            }
        }

        $reflection = new \ReflectionClass($className);
        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            $instance = $reflection->newInstance();
            foreach ($data as $key => $value) {
                if ($reflection->hasProperty($key)) {
                    $prop = $reflection->getProperty($key);
                    if ($prop->isPublic()) {
                        $prop->setValue($instance, $value);
                    }
                }
            }
            return $instance;
        }

        $normalizedMap = [];
        foreach ($data as $key => $value) {
            $normalizedMap[$key] = $value;
            $normalizedMap[self::normalizeKey((string) $key)] = $value;
        }

        $args = [];
        foreach ($constructor->getParameters() as $param) {
            $paramName = $param->getName();
            $normalizedName = self::normalizeKey($paramName);

            if (array_key_exists($paramName, $normalizedMap)) {
                $args[] = self::coerceValue($normalizedMap[$paramName], $param->getType());
            } elseif (array_key_exists($normalizedName, $normalizedMap)) {
                $args[] = self::coerceValue($normalizedMap[$normalizedName], $param->getType());
            } elseif ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } elseif ($param->allowsNull()) {
                $args[] = null;
            } else {
                $args[] = self::defaultForType($param->getType());
            }
        }

        return $reflection->newInstanceArgs($args);
    }

    /**
     * Extracts an associative array from a core model regardless of getter/property style.
     *
     * @return array<string, mixed>
     */
    public static function extractModelData(object $model): array
    {
        if (method_exists($model, 'toArray')) {
            $arr = $model->toArray();
            if (is_array($arr)) {
                return $arr;
            }
        }

        $result = [];
        $reflection = new \ReflectionObject($model);
        foreach ($reflection->getProperties() as $property) {
            if ($property->isInitialized($model)) {
                $result[$property->getName()] = $property->getValue($model);
            }
        }

        return $result;
    }

    private static function registerLocalAutoloader(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Ebsis\\OpenCart4\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $relative = substr($class, strlen($prefix));
            $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }

    private static function loadCore(): void
    {
        if (self::isCoreAvailable()) {
            return;
        }

        $candidates = [];

        if (defined('DIR_STORAGE')) {
            $candidates[] = rtrim((string) DIR_STORAGE, '/\\') . '/vendor/autoload.php';
            $candidates[] = rtrim((string) DIR_STORAGE, '/\\') . '/ebsis-core/src/autoload.php';
        }

        if (defined('DIR_EXTENSION')) {
            $extLib = rtrim((string) DIR_EXTENSION, '/\\') . '/' . self::EXTENSION_CODE . '/system/library';
            $candidates[] = $extLib . '/ebsis/vendor/autoload.php';
            $candidates[] = $extLib . '/ebsis-core/src/autoload.php';
            $candidates[] = $extLib . '/ebsis/core/src/autoload.php';
        }

        // Packaged library sibling, extension-local, and monorepo relative paths
        $candidates[] = dirname(__DIR__) . '/ebsis-core/src/autoload.php';
        $candidates[] = __DIR__ . '/vendor/autoload.php';
        $candidates[] = __DIR__ . '/core/src/autoload.php';
        $candidates[] = dirname(__DIR__, 6) . '/vendor/autoload.php';
        $candidates[] = dirname(__DIR__, 6) . '/ebsis-core/src/autoload.php';

        $checked = [];
        foreach (array_unique($candidates) as $path) {
            $checked[] = $path;
            if (is_file($path)) {
                require_once $path;
                if (self::isCoreAvailable()) {
                    self::$coreSourcePath = $path;
                    self::$coreLoadError = null;
                    return;
                }
            }
        }

        self::$coreLoadError = 'Eklenti paketi eksik yüklenmiş. Lütfen tam kurulum ZIP dosyasını (ebsis-opencart-4x.ocmod.zip) tekrar yükleyin.';
        self::$coreLoadDiagnostics = 'ebsis/core autoloader bulunamadı. Kontrol edilen yollar: ' . implode(', ', $checked);
    }

    private static function normalizeKey(string $key): string
    {
        return strtolower(str_replace(['_', '-'], '', $key));
    }

    private static function coerceValue(mixed $value, ?\ReflectionType $type): mixed
    {
        if (!$type instanceof \ReflectionNamedType) {
            return $value;
        }

        $typeName = $type->getName();
        if ($value === null && $type->allowsNull()) {
            return null;
        }

        return match ($typeName) {
            'string' => is_scalar($value) ? (string) $value : (string) json_encode($value),
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => (bool) $value,
            'array' => is_array($value) ? $value : ($value === null ? [] : [$value]),
            \DateTimeImmutable::class => $value instanceof \DateTimeImmutable
                ? $value
                : new \DateTimeImmutable(is_string($value) && $value !== '' ? $value : 'now'),
            default => $value,
        };
    }

    private static function defaultForType(?\ReflectionType $type): mixed
    {
        if (!$type instanceof \ReflectionNamedType) {
            return null;
        }

        return match ($type->getName()) {
            'string' => '',
            'int' => 0,
            'float' => 0.0,
            'bool' => false,
            'array' => [],
            \DateTimeImmutable::class => new \DateTimeImmutable('now'),
            default => null,
        };
    }
}
