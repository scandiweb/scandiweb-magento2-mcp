<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Api;

use Scandiweb\Mcp\Api\Data\ToolOutcome;

/**
 * One capability of the AI connector. ToolExecutor is the only caller: it checks role scope, ACL and the write
 * switches, validates the arguments, then invokes.
 */
interface ConnectorToolInterface
{
    /** Protocol-visible id, snake_case: area_object_action (e.g. catalog_product_search). */
    public function toolName(): string;

    /** Short label shown by clients next to the call. */
    public function toolTitle(): string;

    /** Read by the model, not by people: when to pick this tool, what it returns, what it will not do. */
    public function aiGuidance(): string;

    /** JSON Schema object; ToolExecutor rejects calls that do not match it. */
    public function argumentsSchema(): array;

    /** Magento ACL id the calling admin's own role must grant, e.g. Magento_Catalog::products. */
    public function requiredPermission(): string;

    /** True for tools that propose store changes; they also need mcp:write and the write switch in config. */
    public function isWrite(): bool;

    /**
     * @param array<string, mixed> $arguments matches argumentsSchema()
     */
    public function invoke(array $arguments): ToolOutcome;
}
