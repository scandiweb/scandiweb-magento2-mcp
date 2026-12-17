<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Change;

use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\Target\ProductTarget;

class ProductUpdate extends AbstractProposeTool implements RoleScopedToolInterface
{
    public function toolName(): string
    {
        return 'catalog_product_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a product change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to one product (name, URL key, price, special price and dates (null removes them), enabled, visibility (not_visible, catalog, search, catalog_search), weight, new from/to dates (news_from_date, news_to_date), tax class (tax_class_id by name or id), descriptions, meta, plus the store\'s own product attributes such as color or gender, dropdowns by option label; fields that cannot be changed are skipped and listed in skipped_fields). '
            . 'URL keys only without store_id; the old URL then 301-redirects if the store\'s permanent-redirect setting is on. '
            . 'Nothing is changed until a human approves it. With store_id the values are for that store view '
            . '(prices for its website when price scope is website); without it, the default scope, which a website with its own '
            . 'price overrides. To change what customers of a website pay, pass that website\'s store_id (see prices_by_website in catalog_product_get).';
    }

    protected function targetType(): string
    {
        return 'product';
    }

    protected function refSchema(): array
    {
        return [
            'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
            'store_id' => ['type' => 'integer', 'minimum' => 0],
        ];
    }

    protected function requiredRefs(): array
    {
        return ['sku'];
    }

    public function argumentsSchema(): array
    {
        $schema = parent::argumentsSchema();
        $target = $this->targets->get('product');
        if ($target instanceof ProductTarget) {
            $schema['properties']['changes'] = self::changesSchema($target);
        }
        return $schema;
    }

    public static function changesSchema(ProductTarget $target): array
    {
        return [
            'type' => 'object',
            'properties' => self::fieldProperties($target->schemaFields()),
            'additionalProperties' => ['type' => ['string', 'number', 'boolean', 'null']],
            'description' => 'Only the fields to change, with their new values. Any other product attribute code of this store (e.g. color, gender; '
                . 'dropdowns by option label) is accepted too; fields that cannot be changed are skipped and listed in skipped_fields.',
        ];
    }

    /**
     * @return array{0: array, 1: array<string, string>} changes that can be proposed, skipped field => reason
     */
    public static function splitChanges(ProductTarget $target, array $changes): array
    {
        $fields = $target->getFields();
        $skipped = [];
        foreach (array_keys($changes) as $code) {
            if (!isset($fields[$code])) {
                $skipped[$code] = $target->whyNot((string)$code);
                unset($changes[$code]);
            }
        }
        return [$changes, $skipped];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        if (!empty($arguments['store_id']) && array_key_exists('url_key', (array)($arguments['changes'] ?? []))) {
            return ToolOutcome::fail('URL keys can only be changed for All Store Views (leave out store_id); Magento rebuilds the URL rewrites then.');
        }
        $target = $this->targets->get('product');
        $skipped = [];
        if ($target instanceof ProductTarget) {
            [$arguments['changes'], $skipped] = self::splitChanges($target, (array)($arguments['changes'] ?? []));
            if (!$arguments['changes'] && $skipped) {
                return ToolOutcome::fail('None of the fields can be changed: ' . self::describe($skipped) . '.');
            }
        }
        $outcome = parent::invoke($arguments);
        return $skipped && !$outcome->failed() ? ToolOutcome::ok($outcome->payload() + ['skipped_fields' => $skipped]) : $outcome;
    }

    public static function describe(array $skipped): string
    {
        return implode('; ', array_map(fn($code, $why) => $code . ' (' . $why . ')', array_keys($skipped), $skipped));
    }

    protected function ref(array $arguments): string
    {
        return $arguments['sku'];
    }
}
