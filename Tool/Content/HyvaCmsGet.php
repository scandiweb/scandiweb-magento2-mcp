<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Content;

use Scandiweb\Mcp\Api\Data\Requirement;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RequirementsAwareToolInterface;
use Scandiweb\Mcp\Model\Compat\Environment;
use Scandiweb\Mcp\Model\Content\HyvaCms;
use Scandiweb\Mcp\Model\Content\HyvaTree;

class HyvaCmsGet implements RequirementsAwareToolInterface
{
    public function __construct(
        private readonly HyvaCms $hyva,
        private readonly \Magento\Framework\AuthorizationInterface $authorization
    ) {
    }

    public function toolName(): string
    {
        return 'hyva_cms_get';
    }

    public function toolTitle(): string
    {
        return 'Hyvä CMS liveview content';
    }

    public function aiGuidance(): string
    {
        return 'The Hyvä CMS liveview content of a CMS page or block: whether liveview is on (then the storefront shows this, not the '
            . 'native CMS content) and a list of text fields you can change, each with the path hyva_cms_update needs. include_raw adds the full JSON trees (large).';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => self::locator() + [
                'include_raw' => ['type' => 'boolean'],
            ],
            'required' => ['entity_type'],
            'additionalProperties' => false,
        ];
    }

    public static function locator(): array
    {
        return [
            'entity_type' => ['type' => 'string', 'enum' => ['page', 'block']],
            'entity_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'CMS page_id / block_id.'],
            'identifier' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Alternative to entity_id.'],
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Backend::content';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function requirements(): array
    {
        return [Requirement::feature(Environment::HYVA_CMS)];
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $type = (string)$arguments['entity_type'];
        // The tool's own ACL is the parent "Content" node, which any CMS-adjacent role holds; reading needs the page/block right.
        if (!$this->authorization->isAllowed($type === 'page' ? 'Magento_Cms::page' : 'Magento_Cms::block')) {
            return ToolOutcome::fail(sprintf('Reading CMS %ss needs the %s permission.', $type, $type === 'page' ? 'Magento_Cms::page' : 'Magento_Cms::block'));
        }
        if (empty($arguments['entity_id']) && empty($arguments['identifier'])) {
            return ToolOutcome::fail('Give entity_id or identifier.');
        }
        $native = $this->hyva->native($type, $arguments['entity_id'] ?? null, $arguments['identifier'] ?? null);
        $companion = $this->hyva->companion($type, $native['id']);
        $result = ['entity_type' => $type, 'entity_id' => $native['id'], 'identifier' => $native['identifier'], 'title' => $native['title']];
        if ($companion === null) {
            return ToolOutcome::ok($result + ['has_liveview' => false,
                'note' => 'No Hyvä liveview content: the storefront shows the native CMS content (cms_page_update / cms_block_update).']);
        }
        $published = HyvaCms::decode($companion->getPublishedContent());
        $draft = HyvaCms::decode($companion->getDraftContent());
        [$nodes, $truncated] = HyvaTree::editableNodes($published);
        [$draftNodes, $draftTruncated] = HyvaTree::editableNodes($draft);
        $result += [
            'has_liveview' => true,
            'liveview_enabled' => (bool)$companion->isLiveviewEnabled(),
            'editable_nodes' => $nodes,
            'editable_nodes_truncated' => $truncated,
            'draft_differs' => $companion->getDraftContent() !== $companion->getPublishedContent(),
        ];
        if ($result['draft_differs']) {
            $result['draft_editable_nodes'] = $draftNodes;
            $result['draft_editable_nodes_truncated'] = $draftTruncated;
        }
        if (!empty($arguments['include_raw'])) {
            $result['published_content'] = $published;
            $result['draft_content'] = $draft;
        }
        return ToolOutcome::ok($result);
    }
}
