<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Controller\Adminhtml\Change;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Raw;

class Index extends AbstractChange implements HttpGetActionInterface
{
    public function execute(): Raw
    {
        $status = (string)$this->getRequest()->getParam('status', 'pending');
        $status = in_array($status, ['pending', 'applied', 'rejected', 'failed', 'reverted', 'expired', 'all'], true) ? $status : 'pending';
        $rows = '';
        $adminId = (int)$this->authSession->getUser()->getId();
        foreach ($this->repository->getList($status === 'all' ? null : $status, null, 200) as $c) {
            if (!$this->changes->isVisibleTo($c, $adminId)) {
                continue;
            }
            $url = $this->getUrl('scandiweb_mcp/change/view', ['_query' => ['id' => $c['uuid']]]);
            $rows .= '<tr><td>' . $this->e($c['created_at']) . '</td><td><span class="st ' . $this->e($c['status']) . '">' . $this->e($c['status']) . '</span></td>'
                . '<td>' . $this->e($c['target_label']) . '</td><td>' . $this->e(implode(', ', array_keys($c['after_values']))) . '</td>'
                . '<td>' . $this->e($c['tool']) . '<br><small>client ' . $this->e($c['client_id']) . ', admin #' . (int)$c['admin_user_id'] . '</small></td>'
                . '<td><a href="' . $this->e($url) . '">Review</a></td></tr>';
        }
        $filters = '';
        foreach (['pending', 'applied', 'rejected', 'failed', 'reverted', 'expired', 'all'] as $s) {
            $filters .= $s === $status ? ' <b>' . $s . '</b>' : ' <a href="' . $this->e($this->getUrl('*/*/*', ['status' => $s])) . '">' . $s . '</a>';
        }
        return $this->page('AI proposed changes', '<h1>AI proposed changes</h1><p>Show:' . $filters . '</p>'
            . ($rows === '' ? '<p>Nothing here.</p>' : '<table><tr><th>Proposed</th><th>Status</th><th>What</th><th>Fields</th><th>By</th><th></th></tr>' . $rows . '</table>'));
    }
}
