<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Tool\Cms;

use Scandiweb\Mcp\Api\RoleScopedToolInterface;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\Target\CmsCreateTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

/**
 * The target (page or block kind) is set in di.xml.
 */
abstract class AbstractCreate extends AbstractActionProposeTool implements RoleScopedToolInterface
{
    public function __construct(
        ChangeService $changes,
        McpTokenUserContext $userContext,
        Config $config,
        private readonly CmsCreateTarget $target
    ) {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    protected function commonProperties(): array
    {
        return [
            'identifier' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
            'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
            'content' => ['type' => 'string', 'maxLength' => 65000, 'description' => 'HTML'],
            'is_active' => ['type' => 'boolean', 'description' => 'Default true.'],
            'stores' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => ['description' => 'Store view code or id'],
                'description' => 'Store views; ["all"] (default) = All Store Views.'],
        ];
    }
}
