<?php
declare(strict_types=1);

namespace Ebsis\PrestaShop\Support;

use DateTimeImmutable;
use DateTimeInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Instantiates ebsis-core models without hard-coding a single constructor signature.
 * Parallel core work may expose fromArray(), public properties, or promoted constructor args.
 */
final class CoreHydrator
{
    /**
     * @param class-string $class
     * @param array<string, mixed> $data
     */
    public static function make(string $class, array $data): object
    {
        if (!class_exists($class)) {
            throw new \RuntimeException('EBSİS core model is missing: ' . $class);
        }

        if (method_exists($class, 'fromArray')) {
            $instance = $class::fromArray($data);
            if (is_object($instance)) {
                return $instance;
            }
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        if ($constructor === null || $constructor->getNumberOfParameters() === 0) {
            $instance = $reflection->newInstance();
            self::assign($instance, $data);

            return $instance;
        }

        $args = [];
        foreach ($constructor->getParameters() as $parameter) {
            $args[] = self::argumentFor($parameter, $data);
        }

        $instance = $reflection->newInstanceArgs($args);
        self::assign($instance, $data);

        return $instance;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function argumentFor(ReflectionParameter $parameter, array $data): mixed
    {
        $name = $parameter->getName();
        $candidates = [$name, self::snake($name), self::camel($name)];

        foreach ($candidates as $key) {
            if (array_key_exists($key, $data)) {
                return self::coerce($data[$key], $parameter);
            }
        }

        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }

        if ($parameter->allowsNull()) {
            return null;
        }

        $type = $parameter->getType();
        if ($type instanceof ReflectionNamedType && $type->isBuiltin()) {
            return match ($type->getName()) {
                'int' => 0,
                'float' => 0.0,
                'bool' => false,
                'array' => [],
                'string' => '',
                default => '',
            };
        }

        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            $typeName = $type->getName();
            if (is_a($typeName, DateTimeInterface::class, true)) {
                return new DateTimeImmutable('now');
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function assign(object $instance, array $data): void
    {
        foreach ($data as $key => $value) {
            $property = (string) $key;
            $setter = 'set' . str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $property)));

            if (method_exists($instance, $setter)) {
                $instance->{$setter}($value);
                continue;
            }

            if (property_exists($instance, $property)) {
                try {
                    $instance->{$property} = $value;
                } catch (\Throwable) {
                    // Readonly promoted properties are already set by the constructor.
                }
            }
        }
    }

    private static function coerce(mixed $value, ReflectionParameter $parameter): mixed
    {
        $type = $parameter->getType();
        if (!$type instanceof ReflectionNamedType || $value === null) {
            return $value;
        }

        $name = $type->getName();
        if ($name === DateTimeImmutable::class || $name === DateTimeInterface::class) {
            if ($value instanceof DateTimeImmutable) {
                return $value;
            }
            if ($value instanceof DateTimeInterface) {
                return DateTimeImmutable::createFromInterface($value);
            }
            if (is_string($value) && $value !== '') {
                return new DateTimeImmutable($value);
            }
        }

        if ($type->isBuiltin()) {
            return match ($name) {
                'int' => (int) $value,
                'float' => (float) $value,
                'bool' => (bool) $value,
                'string' => is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE),
                'array' => is_array($value) ? $value : (array) $value,
                default => $value,
            };
        }

        return $value;
    }

    public static function read(object $object, string $field, mixed $default = null): mixed
    {
        $getter = 'get' . str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $field)));
        if (method_exists($object, $getter)) {
            return $object->{$getter}();
        }

        $camel = self::camel($field);
        $getterCamel = 'get' . ucfirst($camel);
        if (method_exists($object, $getterCamel)) {
            return $object->{$getterCamel}();
        }

        foreach ([$field, $camel, self::snake($field)] as $property) {
            if (isset($object->{$property}) || property_exists($object, $property)) {
                try {
                    return $object->{$property};
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        if (method_exists($object, 'toArray')) {
            $array = $object->toArray();
            if (is_array($array)) {
                foreach ([$field, $camel, self::snake($field)] as $key) {
                    if (array_key_exists($key, $array)) {
                        return $array[$key];
                    }
                }
            }
        }

        return $default;
    }

    private static function snake(string $value): string
    {
        $value = preg_replace('/[A-Z]/', '_$0', $value) ?? $value;

        return strtolower(ltrim($value, '_'));
    }

    private static function camel(string $value): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $value))));
    }
}
