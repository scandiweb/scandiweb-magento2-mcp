<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Cms;

use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\ScopeRules;

class PageGet implements RoleScopedToolInterface
{
    private const MAX_CONTENT = 20000;

    public function __construct(
        private readonly PageRepositoryInterface $repository,
        private readonly AdminScope $adminScope,
        private readonly ScopeRules $scopeRules
    ) {
    }

    public function toolName(): string
    {
        return 'cms_page_get';
    }

    public function toolTitle(): string
    {
        return 'Get CMS page';
    }

    public function aiGuidance(): string
    {
        return 'One CMS page by id with its raw HTML content (truncated at 20000 characters).';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'integer', 'minimum' => 1]],
            'required' => ['id'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Magento_Cms::page';
    }

    public function isWrite(): bool
    {
        return false;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        try {
            $item = $this->repository->getById($arguments['id']);
        } catch (NoSuchEntityException) {
            return ToolOutcome::fail(sprintf('No CMS page with id %d.', $arguments['id']));
        }
        if (!$this->scopeRules->canSeeCms($this->adminScope->current(), 'page', (int)$item->getId())) {
            return ToolOutcome::fail(sprintf('No CMS page with id %d in the store views your admin role may access.', $arguments['id']));
        }
        $content = (string)$item->getContent();
        return ToolOutcome::ok([
            'id' => (int)$item->getId(),
            'identifier' => $item->getIdentifier(),
            'title' => $item->getTitle(),
            'is_active' => (bool)$item->isActive(),
            'url_key' => $item->getIdentifier(), 'meta_title' => $item->getMetaTitle(), 'meta_description' => $item->getMetaDescription(), 'page_layout' => $item->getPageLayout(),
            'content' => mb_strlen($content) > self::MAX_CONTENT ? mb_substr($content, 0, self::MAX_CONTENT) : $content,
            'content_truncated' => mb_strlen($content) > self::MAX_CONTENT,
            'updated_at' => $item->getUpdateTime(),
        ]);
    }
}
