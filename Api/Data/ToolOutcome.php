<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Api\Data;

/**
 * What a connector tool hands back: either a payload for the AI or one plain-language failure line.
 */
final class ToolOutcome
{
    private function __construct(
        private readonly bool $failed,
        private readonly array $payload,
        private readonly ?string $summary
    ) {
    }

    public static function ok(array $payload, ?string $summary = null): self
    {
        return new self(false, $payload, $summary);
    }

    public static function fail(string $reason): self
    {
        return new self(true, ['error' => $reason], $reason);
    }

    public function failed(): bool
    {
        return $this->failed;
    }

    public function payload(): array
    {
        return $this->payload;
    }

    public function failureText(): ?string
    {
        return $this->failed ? $this->summary : null;
    }

    /**
     * Shape of an MCP CallToolResult; successful calls also carry the payload as structuredContent.
     */
    public function toCallResult(): array
    {
        $text = $this->summary
            ?? (string)json_encode($this->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $out = ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $this->failed];
        return $this->failed ? $out : $out + ['structuredContent' => $this->payload];
    }
}
