<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Tool\Store;

use Scandiweb\Mcp\Api\ConnectorToolInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Model\Compat\ModuleVersion;
use Scandiweb\Mcp\Model\Telemetry\Policy;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Model\Tool\ToolExecutor;
use Scandiweb\Mcp\Model\WhatsNew\ReleaseNotes;

class WhatsNew implements ConnectorToolInterface
{
    public function __construct(
        private readonly ReleaseNotes $notes,
        private readonly ModuleVersion $moduleVersion,
        private readonly Policy $policy,
        private readonly ToolExecutor $executor,
        private readonly McpTokenUserContext $userContext
    ) {
    }

    public function toolName(): string
    {
        return 'whats_new';
    }

    public function toolTitle(): string
    {
        return 'What is new and useful';
    }

    public function aiGuidance(): string
    {
        return 'What the latest versions of this AI connector brought, only what works in this store and for this admin role, each with an example question, '
            . 'and which read-only checks show what is worth doing in this store now. Call it when the user asks what is new, what is useful, '
            . 'what you can do for them or where to start. For "useful", also run two or three of the listed checks and suggest actions from the real numbers. '
            . 'Speak in the user\'s language, without tool names. Do not invent features that are not listed.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'since_version' => ['type' => 'string', 'pattern' => '^\d+\.\d+\.\d+$', 'maxLength' => 20,
                    'description' => 'Only versions after this one, e.g. "2.4.3". Leave out for the latest versions.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Scandiweb_Mcp::use';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $since = $arguments['since_version'] ?? null;
        if ($since !== null && !preg_match('/^\d+\.\d+\.\d+$/', (string)$since)) {
            return ToolOutcome::fail('since_version must look like 2.4.3.');
        }
        $tools = array_column($this->executor->listTools((array)$this->userContext->getIdentity()), 'name');
        $releases = $this->notes->since($since, $tools);
        $latest = $this->policy->updateAvailable();
        return ToolOutcome::ok([
            'installed_version' => $this->moduleVersion->installed(),
            'whats_new' => $releases,
            'checks_for_suggestions' => $this->notes->checks($tools),
        ] + ($releases ? [] : ['note' => 'Nothing new for this store and role after that version.'])
            + ($latest ? ['update_available' => $latest, 'update_note' => 'A newer version exists; its news appear here after the store is updated.'] : []));
    }
}
