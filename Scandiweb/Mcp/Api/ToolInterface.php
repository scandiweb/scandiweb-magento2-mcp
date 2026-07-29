<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Api;

/**
 * An MCP tool. Register implementations by DI-merging them into
 * {@see \Scandiweb\Mcp\Model\ToolPool}'s `tools` argument.
 *
 * Tools with a public `setAuthContext(AuthContextInterface)` method receive the
 * authenticated admin context before execute() is called.
 */
interface ToolInterface
{
    public function getName(): string;

    public function getTitle(): string;

    public function getDescription(): string;

    /**
     * JSON Schema for the tool's arguments. Must be a non-empty object schema.
     *
     * @return array<string,mixed>
     */
    public function getInputSchema(): array;

    /**
     * Execute the tool. Return either a success payload or an error envelope:
     *   ['error' => ['message' => string], ...]  → treated as a failure.
     * Prefer returning errors over throwing; the server wraps thrown exceptions too.
     *
     * @param array<string,mixed> $arguments
     * @return array<string,mixed>
     */
    public function execute(array $arguments): array;
}
