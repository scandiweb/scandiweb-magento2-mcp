<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Model;

use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Api\ToolInterface;

/**
 * Registry of MCP tools, populated via DI. Invalid or schema-less tools are skipped.
 */
class ToolPool
{
    /** @var ToolInterface[] keyed by DI name */
    private array $tools = [];

    private LoggerInterface $logger;

    /**
     * @param array<string,mixed> $tools
     */
    public function __construct(LoggerInterface $logger, array $tools = [])
    {
        $this->logger = $logger;

        foreach ($tools as $key => $tool) {
            if (!$tool instanceof ToolInterface) {
                $this->logger->warning(sprintf(
                    'Scandiweb_Mcp ToolPool: "%s" (%s) is not a %s and was skipped.',
                    $key,
                    is_object($tool) ? get_class($tool) : gettype($tool),
                    ToolInterface::class
                ));
                continue;
            }
            if (empty($tool->getInputSchema())) {
                continue;
            }
            $this->tools[$key] = $tool;
        }
    }

    /**
     * @return ToolInterface[]
     */
    public function getTools(): array
    {
        return $this->tools;
    }

    public function getTool(string $name): ?ToolInterface
    {
        foreach ($this->tools as $tool) {
            if ($tool->getName() === $name) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * MCP tools/list payload.
     *
     * @return array<int,array<string,mixed>>
     */
    public function getToolsListForMcp(): array
    {
        $result = [];
        foreach ($this->tools as $tool) {
            $result[] = [
                'name'        => $tool->getName(),
                'description' => $tool->getDescription(),
                'inputSchema' => $tool->getInputSchema(),
            ];
        }

        return $result;
    }
}
