<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Catalog;

use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Catalog\Gallery;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\ProductImageAddTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class ProductImageAdd extends AbstractActionProposeTool implements RoleScopedToolInterface
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly ProductImageAddTarget $target
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    public function toolName(): string
    {
        return 'catalog_product_image_add';
    }

    public function toolTitle(): string
    {
        return 'Propose adding a product image or video from a URL';
    }

    public function aiGuidance(): string
    {
        return 'Proposes adding an image to a product gallery from an https URL on a host the store allows (an admin sets the hosts on '
            . 'Scandiweb > Scandiweb AI Connector for Magento > Connect AI). JPG, PNG or GIF up to 10 MB; private and internal addresses are refused. Optional label, position, '
            . 'hidden, and roles (base, small, thumbnail, swatch). Nothing is downloaded into the store until a human approves. '
            . 'Revert removes it and gives the roles back. For a product video give video_url (YouTube or Vimeo; optional video_title and '
            . 'video_description): url is then its preview image; for YouTube it may be left out and the video\'s own thumbnail is used.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sku' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'url' => ['type' => 'string', 'minLength' => 9, 'maxLength' => 2000, 'description' => 'https URL of the image (for a video: its preview image).'],
                'video_url' => ['type' => 'string', 'maxLength' => 500, 'description' => 'YouTube or Vimeo link, to add a video instead of an image.'],
                'video_title' => ['type' => 'string', 'maxLength' => 255],
                'video_description' => ['type' => 'string', 'maxLength' => 2000],
                'label' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Alt text.'],
                'position' => ['type' => 'integer', 'minimum' => 0],
                'hidden' => ['type' => 'boolean', 'description' => 'Hide from the product page. Default false.'],
                'roles' => ['type' => 'array', 'maxItems' => 4, 'items' => ['type' => 'string', 'enum' => array_keys(Gallery::ROLES)]],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['sku'],
            'additionalProperties' => false,
        ];
    }
}
