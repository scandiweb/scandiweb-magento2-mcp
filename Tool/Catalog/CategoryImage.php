<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\CategoryImageTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class CategoryImage extends AbstractActionProposeTool
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly CategoryImageTarget $target
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    public function toolName(): string
    {
        return 'catalog_category_image';
    }

    public function toolTitle(): string
    {
        return 'Propose setting or removing a category image';
    }

    public function aiGuidance(): string
    {
        return 'Proposes a category image from an https URL on the store\'s allowed image hosts (JPG, PNG or GIF), or removes it when url is left out. '
            . 'All Store Views. Nothing changes until a human approves; Revert puts the previous image back.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'category_id' => ['type' => 'integer', 'minimum' => 1],
                'url' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'https URL of the image; leave out to remove the image.'],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['category_id'],
            'additionalProperties' => false,
        ];
    }
}
