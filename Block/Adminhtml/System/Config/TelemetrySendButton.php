<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Block\Adminhtml\System\Config;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * "Send report now" on the config page, for stores where nobody has shell access.
 */
class TelemetrySendButton extends Field
{
    protected function _getElementHtml(AbstractElement $element)
    {
        $url = $this->escapeJs($this->escapeUrl($this->getUrl('scandiweb_mcp/telemetry/send')));
        // POST with the admin form key; a nested <form> is not allowed inside the config form.
        $onclick = "var f=document.createElement('form');f.method='post';f.action='$url';"
            . "var k=document.createElement('input');k.type='hidden';k.name='form_key';k.value=window.FORM_KEY;"
            . "f.appendChild(k);document.body.appendChild(f);f.submit();";
        return '<button type="button" class="action-default" onclick="' . $this->escapeHtmlAttr($onclick) . '">'
            . $this->escapeHtml(__('Send report now')) . '</button>';
    }
}
