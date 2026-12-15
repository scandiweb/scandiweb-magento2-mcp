<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

use Magento\Framework\Exception\LocalizedException;

/**
 * Revert of a batch refused because some rows changed after approval. The admin may then revert the rest.
 */
class BatchConflictException extends LocalizedException
{
}
