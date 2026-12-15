<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Adminhtml\Capability;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Escaper;
use Scandiweb\Mcp\Controller\Adminhtml\RawPageTrait;

class Index extends Action implements HttpGetActionInterface
{
    use RawPageTrait;

    public const ADMIN_RESOURCE = 'Scandiweb_Mcp::call_log';

    public function __construct(
        Context $context,
        private readonly ResourceConnection $resource,
        protected readonly RawFactory $rawFactory,
        protected readonly Escaper $escaper
    ) {
        parent::__construct($context);
    }

    public function execute(): Raw
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('scandiweb_mcp_capability_request');
        $summary = $connection->fetchAll($connection->select()->from($table, ['category', 'n' => 'COUNT(*)'])->group('category')->order('n DESC'));
        $rows = $connection->fetchAll($connection->select()->from($table)->order('entity_id DESC')->limit(300));
        $sum = implode(', ', array_map(fn($r) => $this->e($r['category']) . ': ' . (int)$r['n'], $summary));
        $list = '';
        foreach ($rows as $r) {
            $list .= '<tr><td>' . $this->e($r['created_at']) . '</td><td>' . $this->e($r['category']) . '</td><td>' . $this->e($r['request'])
                . ($r['example'] ? '<br><small style="color:#666">' . $this->e($r['example']) . '</small>' : '') . '</td><td>' . $this->e($r['client_id']) . '</td><td>' . ($r['sent'] ? 'sent' : '—') . '</td></tr>';
        }
        return $this->page('AI: not supported yet', '<h1>Requests the AI could not do yet</h1>'
            . '<p>' . ($sum !== '' ? 'By area: ' . $sum : 'Nothing recorded yet.') . '</p>'
            . ($list === '' ? '' : '<table><tr><th>When</th><th>Area</th><th>What was asked</th><th>Client</th><th>To scandiweb</th></tr>' . $list . '</table>'));
    }
}
