<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Compat;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Escaper;
use Magento\Framework\Notification\MessageInterface;

/**
 * Admin system message: read-only by scandiweb, below the minimum supported version, update available, untested Magento.
 */
class AdminNotice implements MessageInterface
{
    private ?array $notices = null;

    public function __construct(
        private readonly CompatReport $report,
        private readonly AuthorizationInterface $authorization,
        private readonly Escaper $escaper
    ) {
    }

    public function getIdentity()
    {
        return 'scandiweb_mcp_compat_' . md5(implode('|', $this->notices()));
    }

    public function isDisplayed()
    {
        return $this->notices() !== [] && $this->authorization->isAllowed('Scandiweb_Mcp::connector_settings');
    }

    public function getText()
    {
        return implode('<br/>', array_map(fn($n) => $this->escaper->escapeHtml($n), $this->notices()));
    }

    public function getSeverity()
    {
        return $this->report->isSerious() ? self::SEVERITY_MAJOR : self::SEVERITY_NOTICE;
    }

    private function notices(): array
    {
        return $this->notices ??= $this->report->notices();
    }
}
