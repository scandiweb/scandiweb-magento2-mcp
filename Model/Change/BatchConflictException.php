<?php
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

use Magento\Framework\Exception\LocalizedException;

/**
 * Revert of a batch refused because some rows changed after approval. The admin may then revert the rest.
 */
class BatchConflictException extends LocalizedException
{
}
