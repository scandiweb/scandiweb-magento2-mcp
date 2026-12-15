<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Scandiweb\Mcp\Model\Compat\CompatReport;

/**
 * Read-only status row on the connector's config page: versions, tested range, notices, tools this store lacks.
 */
class CompatibilityStatus extends Field
{
    public function __construct(
        Context $context,
        private readonly CompatReport $report,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    protected function _getElementHtml(AbstractElement $element)
    {
        $s = $this->report->summary();
        $e = fn($v) => $this->escapeHtml((string)$v);
        $html = '<div class="scandiweb-mcp-compat">';
        foreach ($s['notices'] ?? [] as $notice) {
            $html .= '<div class="message message-warning"><div>' . $e($notice) . '</div></div>';
        }
        $html .= sprintf(
            '<p>Connector %s on %s %s. Tested on Magento %s: <strong>%s</strong>.</p>',
            $e($s['connector_version']), $e($s['edition']), $e($s['magento']), $e($s['tested_magento']),
            $s['tested'] ? 'yes' : 'no'
        );
        $features = [];
        foreach ($s['features'] as $name => $value) {
            $features[] = $e($name) . ': ' . $e(is_bool($value) ? ($value ? 'yes' : 'no') : $value);
        }
        $html .= '<p>Detected: ' . implode(', ', $features) . '.</p>';
        $tools = (array)$s['tools_not_available'];
        if ($tools) {
            $html .= '<p>Tools not offered on this store:</p><ul>';
            foreach ($tools as $name => $reason) {
                $html .= '<li><code>' . $e($name) . '</code>: ' . $e($reason) . '</li>';
            }
            $html .= '</ul>';
        }
        return $html . '</div>';
    }
}
