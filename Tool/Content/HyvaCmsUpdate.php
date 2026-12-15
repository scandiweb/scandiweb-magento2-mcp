<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Content;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Api\Data\Requirement;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RequirementsAwareToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\Target\HyvaCmsTarget;
use Scandiweb\Mcp\Model\Change\TargetPool;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Content\HyvaCms;
use Scandiweb\Mcp\Model\Content\HyvaTree;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractProposeTool;

class HyvaCmsUpdate extends AbstractProposeTool implements RequirementsAwareToolInterface
{
    public function __construct(
        ChangeService $changes,
        TargetPool $targets,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly HyvaCms $hyva,
        private readonly HyvaCmsTarget $target,
        private readonly AuthorizationInterface $authorization
    ) {
        parent::__construct($changes, $targets, $userContext, $config);
    }

    public function toolName(): string
    {
        return 'hyva_cms_update';
    }

    public function toolTitle(): string
    {
        return 'Propose a Hyvä CMS liveview change';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a change to the Hyvä CMS liveview content of a CMS page or block (what the storefront shows when liveview is on): '
            . 'search + replace across all text leaves, replacements [{path, value}] with paths from hyva_cms_get, a full JSON tree (content), '
            . 'and/or switching liveview on or off. target: draft, published or both (default both = live after approval). '
            . 'Nothing changes until a human approves; Revert puts the old JSON back.';
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::HYVA_CMS)];
    }

    protected function targetType(): string
    {
        return HyvaCmsTarget::TYPE;
    }

    protected function refSchema(): array
    {
        return HyvaCmsGet::locator();
    }

    protected function requiredRefs(): array
    {
        return ['entity_type'];
    }

    protected function ref(array $arguments): string
    {
        if (empty($arguments['entity_id']) && empty($arguments['identifier'])) {
            throw new LocalizedException(__('Give entity_id or identifier.'));
        }
        $native = $this->hyva->native((string)$arguments['entity_type'], $arguments['entity_id'] ?? null, $arguments['identifier'] ?? null);
        return HyvaCmsTarget::ref((string)$arguments['entity_type'], $native['id']);
    }

    protected function storeId(array $arguments): ?int
    {
        return null;
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => $this->refSchema() + [
                'search' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5000],
                'replace' => ['type' => 'string', 'maxLength' => 5000],
                'replacements' => ['type' => 'array', 'maxItems' => 200, 'items' => ['type' => 'object', 'properties' => [
                    'path' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1000],
                    'value' => ['type' => 'string', 'maxLength' => 20000],
                ], 'required' => ['path', 'value'], 'additionalProperties' => false]],
                'content' => ['type' => 'object', 'description' => 'A full JSON component tree (replaces everything).'],
                'liveview_enabled' => ['type' => 'boolean'],
                'target' => ['type' => 'string', 'enum' => ['draft', 'published', 'both'], 'description' => 'Default both.'],
                'reason' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why, in one sentence. Shown to the approving admin.'],
            ],
            'required' => ['entity_type'],
            'additionalProperties' => false,
        ];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $ref = $this->ref($arguments);
        foreach ($this->target->requiredPermissionsForRef($ref) as $resource) {
            if (!$this->authorization->isAllowed($resource)) {
                return ToolOutcome::fail(sprintf('Your admin role does not have access to %s.', $resource));
            }
        }
        $current = $this->target->load($ref, null)['values'];
        $columns = match ($arguments['target'] ?? 'both') {
            'draft' => ['draft_content'],
            'published' => ['published_content'],
            default => ['draft_content', 'published_content'],
        };
        $changes = [];
        $counts = [];
        $edits = isset($arguments['search']) || !empty($arguments['replacements']) || isset($arguments['content']);
        foreach ($edits ? $columns : [] as $column) {
            if (isset($arguments['content'])) {
                $changes[$column] = HyvaCms::encode((array)$arguments['content']);
                continue;
            }
            $tree = HyvaCms::decode($current[$column]) ?? throw new LocalizedException(__('The %1 is empty or not JSON; send a full tree in content instead.', $column));
            $count = isset($arguments['search']) ? HyvaTree::replace($tree, (string)$arguments['search'], (string)($arguments['replace'] ?? '')) : 0;
            foreach ((array)($arguments['replacements'] ?? []) as $r) {
                if (!HyvaTree::set($tree, (string)$r['path'], (string)$r['value'])) {
                    throw new LocalizedException(__('No text at path %1 in %2 (see editable_nodes in hyva_cms_get).', $r['path'], $column));
                }
                $count++;
            }
            $counts[$column] = $count;
            if ($count > 0) {
                $changes[$column] = HyvaCms::encode($tree);
            }
        }
        if (array_key_exists('liveview_enabled', $arguments)) {
            $changes['is_liveview_enabled'] = (bool)$arguments['liveview_enabled'];
        }
        if (!$changes) {
            return ToolOutcome::fail($edits ? 'The search text was not found in any text leaf; nothing to change.' : 'No change given.');
        }
        $arguments['changes'] = $changes;
        $result = parent::invoke($arguments);
        return $counts && !$result->failed() ? ToolOutcome::ok(['leaves_changed' => $counts] + $result->payload()) : $result;
    }
}
