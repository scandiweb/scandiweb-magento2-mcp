<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Tool;

use Scandiweb\Mcp\Api\ConnectorToolInterface;

/**
 * Every tool the connector knows, keyed by tool name. Tools arrive through the di.xml "toolList" argument, so other
 * modules can add their own.
 */
class ToolBox
{
    /** @var array<string, ConnectorToolInterface> */
    private array $byName = [];

    public function __construct(array $toolList = [])
    {
        foreach (array_filter($toolList, static fn($t) => $t instanceof ConnectorToolInterface) as $tool) {
            $this->byName[$tool->toolName()] = $tool;
        }
        ksort($this->byName);
    }

    public function find(string $toolName): ?ConnectorToolInterface
    {
        return $this->byName[$toolName] ?? null;
    }

    /**
     * @return array<string, ConnectorToolInterface> sorted by name
     */
    public function members(): array
    {
        return $this->byName;
    }
}
