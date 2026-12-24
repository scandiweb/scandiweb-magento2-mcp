<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Model\Record;

use Magento\Framework\Exception\LocalizedException;

/**
 * Reads and sets a record through the getters and setters its data interface declares, never through raw model data.
 */
class RecordFields
{
    private const SKIPPED = ['getExtensionAttributes', 'getCustomAttributes', 'getCustomAttribute', 'getIdentities'];
    private const MAX_DEPTH = 4;

    /** @return array<string, array{getter: string, setter: ?string, type: string, nullable: bool}> */
    public function describe(string $entity): array
    {
        $class = new \ReflectionClass($entity);
        $fields = [];
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();
            if ($method->isStatic() || $method->getNumberOfRequiredParameters() > 0 || in_array($name, self::SKIPPED, true)
                || !preg_match('/^(get|is|has)([A-Z]\w*)$/', $name, $m)) {
                continue;
            }
            $setter = null;
            foreach (['set' . $m[2], 'setIs' . $m[2]] as $candidate) {
                if ($class->hasMethod($candidate) && $class->getMethod($candidate)->getNumberOfRequiredParameters() === 1) {
                    $setter = $class->getMethod($candidate);
                    break;
                }
            }
            // A class has more getters than data; one with a setter next to it is a field.
            if (!$class->isInterface() && ($setter === null || $method->getDeclaringClass()->getName() !== $entity)) {
                continue;
            }
            $type = $setter?->getParameters()[0]->getType();
            $plain = $type instanceof \ReflectionNamedType && $type->isBuiltin();
            $writable = $setter !== null && ($type === null || $plain);
            $field = self::snake($m[1] === 'get' ? $m[2] : ucfirst($m[1]) . $m[2]);
            $fields[$field] = [
                'getter' => $name,
                'setter' => $writable ? $setter->getName() : null,
                'type' => $plain ? $type->getName() : 'mixed',
                'nullable' => $type === null || $type->allowsNull(),
            ];
        }
        return $fields;
    }

    /** @return array<string, mixed> */
    public function read(object $record, string $entity): array
    {
        $values = [];
        foreach ($this->describe($entity) as $field => $info) {
            try {
                $value = $record->{$info['getter']}();
            } catch (\Throwable) {
                // e.g. a getter declared as int on an empty column
                $value = null;
            }
            if (!is_object($value) || $value instanceof \DateTimeInterface || $value instanceof \Stringable) {
                $values[$field] = self::plain($value);
            }
        }
        return $values;
    }

    /**
     * @param array<string, mixed> $values
     * @throws LocalizedException
     */
    public function set(object $record, string $entity, array $values): void
    {
        $fields = $this->describe($entity);
        foreach ($values as $field => $value) {
            $info = $fields[$field] ?? null;
            if ($info === null || $info['setter'] === null) {
                throw new LocalizedException(__('The field "%1" cannot be changed. Fields that can: %2.', $field, implode(', ', self::writable($fields))));
            }
            $record->{$info['setter']}(self::cast($field, $value, $info['type'], $info['nullable']));
        }
    }

    /** @return string[] */
    public static function writable(array $fields): array
    {
        return array_keys(array_filter($fields, static fn(array $f): bool => $f['setter'] !== null));
    }

    /** @throws LocalizedException */
    public static function cast(string $field, mixed $value, string $type, bool $nullable): mixed
    {
        if ($value === null) {
            if (!$nullable) {
                throw new LocalizedException(__('The field "%1" cannot be empty.', $field));
            }
            return null;
        }
        $ok = match ($type) {
            'int' => filter_var($value, FILTER_VALIDATE_INT) !== false || is_bool($value),
            'float' => is_numeric($value),
            'bool' => is_bool($value) || in_array($value, [0, 1, '0', '1'], true),
            'string' => is_scalar($value),
            'array' => is_array($value),
            default => is_scalar($value) || is_array($value),
        };
        if (!$ok) {
            throw new LocalizedException(__('The field "%1" needs a value of type %2.', $field, $type));
        }
        return match ($type) {
            'int' => (int)$value,
            'float' => (float)$value,
            'bool' => (bool)$value,
            'string' => (string)$value,
            default => $value,
        };
    }

    private static function plain(mixed $value, int $depth = 0): mixed
    {
        return match (true) {
            is_array($value) => $depth >= self::MAX_DEPTH ? null : array_map(
                static fn($v) => self::plain($v, $depth + 1),
                array_filter($value, static fn($v) => !is_object($v) || $v instanceof \DateTimeInterface || $v instanceof \Stringable)
            ),
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_object($value) => (string)$value,
            is_resource($value) => null,
            default => $value,
        };
    }

    private static function snake(string $name): string
    {
        return strtolower((string)preg_replace(['/([a-z\d])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'], '$1_$2', $name));
    }
}
