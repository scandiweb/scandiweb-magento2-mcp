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
use Scandiweb\Mcp\Model\Change\Target\AttributeOptionTarget;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Tool\Change\AbstractActionProposeTool;

class AttributeOptionAdd extends AbstractActionProposeTool
{
    public function __construct(ChangeService $changes, McpTokenUserContext $userContext, Config $config, private readonly AttributeOptionTarget $target)
    {
        parent::__construct($changes, $userContext, $config);
    }

    protected function target(): PreparingTargetInterface
    {
        return $this->target;
    }

    public function toolName(): string
    {
        return 'catalog_attribute_option_add';
    }

    public function toolTitle(): string
    {
        return 'Propose new dropdown options';
    }

    public function aiGuidance(): string
    {
        return 'Proposes adding options to a dropdown or multiselect product attribute, for example a new brand or colour. Labels that already exist are refused. After approval use the new label in catalog_product_update. Nothing changes until a human approves; Revert deletes the options while no product uses them.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'attribute_code' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 60],
                'labels' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255]],
                'reason' => self::reasonProperty(),
            ],
            'required' => ['attribute_code', 'labels'],
            'additionalProperties' => false,
        ];
    }
}
