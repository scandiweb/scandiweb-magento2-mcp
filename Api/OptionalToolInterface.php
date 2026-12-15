<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Api;

/**
 * A tool offered only when a store setting or a runtime condition allows it (approving in chat, the REST bridge, MSI
 * not half-installed). Fixed needs (Magento version, edition, a module) are declared with RequirementsAwareToolInterface
 * instead. When not offered it stays out of tools/list and a call gets the reason.
 */
interface OptionalToolInterface extends ConnectorToolInterface
{
    public function isOffered(): bool;

    /** Plain-language reason shown to the AI when isOffered() is false. */
    public function notOfferedReason(): string;
}
