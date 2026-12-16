<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Tool;

/**
 * The JSON Schema subset our tools use: type, properties, required, additionalProperties,
 * enum, minimum/maximum, minLength/maxLength, format (date, datetime), items, maxItems.
 */
class SchemaValidator
{
    /**
     * @return string[] errors; empty when valid
     */
    public function validate(mixed $value, array $schema, string $path = 'arguments'): array
    {
        $errors = [];
        $type = $schema['type'] ?? null;
        if ($type !== null && !array_filter((array)$type, fn($t) => $this->isType($value, $t))) {
            return [sprintf('%s must be of type %s.', $path, implode(' or ', (array)$type))];
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            $errors[] = sprintf('%s must be one of: %s.', $path, implode(', ', $schema['enum']));
        }
        if (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = sprintf('%s must be >= %s.', $path, $schema['minimum']);
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = sprintf('%s must be <= %s.', $path, $schema['maximum']);
            }
        }
        if (is_string($value)) {
            if (isset($schema['minLength']) && mb_strlen($value) < $schema['minLength']) {
                $errors[] = sprintf('%s must be at least %d characters.', $path, $schema['minLength']);
            }
            if (isset($schema['maxLength']) && mb_strlen($value) > $schema['maxLength']) {
                $errors[] = sprintf('%s must be at most %d characters.', $path, $schema['maxLength']);
            }
            if (isset($schema['format']) && !$this->matchesFormat($value, $schema['format'])) {
                $errors[] = sprintf(
                    '%s must be a real date as %s.',
                    $path,
                    $schema['format'] === 'date' ? 'YYYY-MM-DD' : 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS'
                );
            }
        }
        if ($type === 'array') {
            if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                $errors[] = sprintf('%s must have at most %d items.', $path, $schema['maxItems']);
            }
            foreach ($value as $i => $item) {
                array_push($errors, ...$this->validate($item, $schema['items'] ?? [], $path . '[' . $i . ']'));
            }
        }
        if ($type === 'object') {
            $properties = (array)($schema['properties'] ?? []);
            foreach ($schema['required'] ?? [] as $required) {
                if (!array_key_exists($required, $value)) {
                    $errors[] = sprintf('%s.%s is required.', $path, $required);
                }
            }
            foreach ($value as $key => $item) {
                if (isset($properties[$key])) {
                    array_push($errors, ...$this->validate($item, $properties[$key], $path . '.' . $key));
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = sprintf('%s.%s is not a known argument.', $path, $key);
                }
            }
        }
        return $errors;
    }

    // "datetime" is our own name (Y-m-d or Y-m-d H:i:s); clients ignore formats they don't know.
    private function matchesFormat(string $value, string $format): bool
    {
        $patterns = match ($format) {
            'date' => ['Y-m-d'],
            'datetime' => ['Y-m-d', 'Y-m-d H:i:s'],
            default => null,
        };
        if ($patterns === null) {
            return true;
        }
        foreach ($patterns as $pattern) {
            $parsed = \DateTimeImmutable::createFromFormat('!' . $pattern, $value);
            if ($parsed !== false && $parsed->format($pattern) === $value) {
                return true;
            }
        }
        return false;
    }

    private function isType(mixed $value, string $type): bool
    {
        return match ($type) {
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            default => true,
        };
    }
}
