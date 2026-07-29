<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

class LogLevel implements OptionSourceInterface
{
    public const LEVEL_BASIC = 'basic';
    public const LEVEL_DEBUG = 'debug';

    public function toOptionArray(): array
    {
        return [
            ['value' => self::LEVEL_BASIC, 'label' => __('Basic')],
            ['value' => self::LEVEL_DEBUG, 'label' => __('Debug')],
        ];
    }
}
