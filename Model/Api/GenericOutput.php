<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Model\Api;

use Magento\Framework\Reflection\MethodsMap;
use Magento\Framework\Webapi\ServiceOutputProcessor;

/**
 * Some APIs declare a generic result (SearchResultsInterface), so Magento outputs every record as an empty array.
 * Fills those with the fields of the data interface each record really implements; never with raw model data.
 */
class GenericOutput
{
    /** @var array<string, string> */
    private array $types = [];

    public function __construct(
        private readonly ServiceOutputProcessor $outputProcessor,
        private readonly MethodsMap $methodsMap
    ) {
    }

    public function fill(mixed $result, mixed $output): mixed
    {
        if ($output === [] && is_object($result)) {
            return $this->convert($result);
        }
        if (!is_array($output)) {
            return $output;
        }
        if (is_array($result)) {
            return $this->fillList($result, $output);
        }
        if (is_object($result) && is_array($output['items'] ?? null) && method_exists($result, 'getItems')) {
            $output['items'] = $this->fillList((array)$result->getItems(), $output['items']);
        }
        return $output;
    }

    private function fillList(array $records, array $output): array
    {
        $records = array_values($records);
        if (count($records) !== count($output)) {
            return $output;
        }
        foreach ($output as $i => $row) {
            if ($row === [] && is_object($records[$i] ?? null)) {
                $output[$i] = $this->convert($records[$i]);
            }
        }
        return $output;
    }

    private function convert(object $record): array
    {
        $type = $this->types[$record::class] ??= $this->dataInterface($record);
        if ($type === '') {
            return [];
        }
        try {
            return (array)$this->outputProcessor->convertValue($record, $type);
        } catch (\Throwable) {
            return [];
        }
    }

    /** The most specific Api\Data interface, the one with most fields when there are several. */
    private function dataInterface(object $record): string
    {
        $found = array_filter(
            class_implements($record),
            static fn(string $i): bool => str_contains($i, '\\Api\\Data\\') && !str_starts_with($i, 'Magento\\Framework\\')
        );
        $best = '';
        $most = 0;
        foreach ($found as $interface) {
            if (array_filter($found, static fn(string $other): bool => is_subclass_of($other, $interface))) {
                continue;
            }
            try {
                $fields = count(array_filter(
                    array_keys($this->methodsMap->getMethodsMap($interface)),
                    fn(string $method): bool => $this->methodsMap->isMethodValidForDataField($interface, $method)
                ));
            } catch (\Throwable) {
                continue;
            }
            if ($fields > $most) {
                [$best, $most] = [$interface, $fields];
            }
        }
        return $best;
    }
}
