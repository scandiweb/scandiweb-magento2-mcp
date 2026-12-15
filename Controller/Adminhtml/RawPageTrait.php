<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Adminhtml;

use Magento\Framework\Controller\Result\Raw;

/**
 * Small server-rendered admin pages (no UI components): escaping and a shared layout.
 * Needs $this->escaper and $this->rawFactory in the using class.
 */
trait RawPageTrait
{
    protected function e(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        return $value === null ? '<i style="color:#999">empty</i>' : $this->escaper->escapeHtml((string)$value);
    }

    protected function page(string $title, string $body): Raw
    {
        return $this->rawFactory->create()
            ->setHeader('Content-Type', 'text/html; charset=utf-8', true)
            ->setHeader('X-Frame-Options', 'DENY', true)
            ->setHeader('Cache-Control', 'no-store', true)
            ->setContents('<!doctype html><meta charset="utf-8"><title>' . $this->e($title) . '</title>'
                . '<style>body{font-family:sans-serif;max-width:980px;margin:2em auto;line-height:1.45}'
                . 'table{border-collapse:collapse;width:100%}td,th{border:1px solid #ddd;padding:6px 8px;vertical-align:top;text-align:left}'
                . 'th{background:#f5f5f5}.pre{white-space:pre-wrap;max-height:260px;overflow:auto;font-family:monospace;font-size:12px}'
                . '.st{display:inline-block;padding:1px 8px;border-radius:10px;background:#eee}.pending{background:#fff3cd}.applied{background:#d4edda}'
                . '.failed,.rejected{background:#f8d7da}button{padding:7px 18px;margin-right:8px}</style>'
                . '<p><a href="' . $this->e($this->getUrl('scandiweb_mcp/change/index')) . '">AI proposed changes</a> · <a href="' . $this->e($this->getUrl('scandiweb_mcp/client/index')) . '">AI clients and tokens</a> · <a href="' . $this->e($this->getUrl('scandiweb_mcp/capability/index')) . '">Not supported yet</a></p>' . $body);
    }
}
