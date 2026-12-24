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
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Change\BatchConflictException;
use Scandiweb\Mcp\Model\Content\PageBuilderHtml;

/**
 * Review page linked from the AI chat. GET skips the URL secret key (the link comes from outside the admin);
 * Approve / Reject / Revert are POSTs protected by the admin form key.
 */
class View extends AbstractChange implements HttpGetActionInterface, HttpPostActionInterface
{
    protected $_publicActions = ['view'];

    public function execute(): ResultInterface
    {
        $uuid = (string)$this->getRequest()->getParam('id');
        if ($this->getRequest()->isPost()) {
            $adminId = (int)$this->authSession->getUser()->getId();
            try {
                match ((string)$this->getRequest()->getPost('action')) {
                    'approve' => $this->changes->approve($uuid, $adminId, 'admin'),
                    'reject' => $this->changes->reject($uuid, $adminId, 'admin'),
                    'revert' => $this->changes->revert($uuid, $adminId),
                    'revert_rest' => $this->changes->revert($uuid, $adminId, true),
                    default => throw new LocalizedException(__('Unknown action.')),
                };
                $this->messageManager->addSuccessMessage(__('Done.'));
            } catch (BatchConflictException $e) {
                $this->messageManager->addErrorMessage($e->getMessage());
                return $this->resultRedirectFactory->create()->setPath('*/*/view', ['_query' => ['id' => $uuid, 'conflicts' => 1]]);
            } catch (LocalizedException $e) {
                $this->messageManager->addErrorMessage($e->getMessage());
            }
            return $this->resultRedirectFactory->create()->setPath('*/*/view', ['_query' => ['id' => $uuid]]);
        }

        $change = $this->repository->get($uuid);
        if ($change === null || !$this->changes->isVisibleTo($change, (int)$this->authSession->getUser()->getId())) {
            return $this->page('Not found', '<h1>Change not found</h1>');
        }
        $change = $this->changes->forViewer($change);
        $isAction = isset($change['after_values']['what_happens']) && $change['target_type'] !== 'api_call';
        $isBatch = !empty($change['after_values']['batch']);
        $diff = '';
        $inherits = $change['target_type'] === 'category' && $change['store_id'];
        $config = $change['target_type'] === 'config';
        foreach ($isAction || $isBatch || $change['target_type'] === 'api_call' ? [] : $change['after_values'] as $field => $after) {
            $before = $change['before_values'][$field] ?? null;
            $risks = is_string($after) ? \Scandiweb\Mcp\Model\Change\HtmlRisk::scan($after, is_string($before) ? $before : null) : [];
            $diff .= '<tr><td><b>' . $this->e($field) . '</b>'
                . ($risks ? '<p style="color:#a00;font-weight:bold">Adds ' . $this->e(implode(', ', $risks)) . '. This runs in every visitor\'s browser: approve only if you expected it.</p>' : '')
                . '</td><td><div class="pre">' . ($config ? $this->configValue($before) : $this->value($before, $inherits))
                . '</div></td><td><div class="pre">' . ($config ? $this->configValue($after) : $this->value($after, $inherits)) . '</div></td></tr>';
        }
        $messages = '';
        foreach ($this->messageManager->getMessages(true)->getItems() as $m) {
            $messages .= '<p style="padding:8px;background:' . ($m->getType() === 'error' ? '#f8d7da' : '#d4edda') . '">' . $this->e($m->getText()) . '</p>';
        }
        $buttons = '';
        if ($change['status'] === 'pending') {
            $buttons = '<button name="action" value="approve" type="submit">Approve and apply</button><button name="action" value="reject" type="submit">Reject</button>';
        } elseif ($change['status'] === 'applied' && $this->changes->canRevert($change)) {
            $buttons = '<button name="action" value="revert" type="submit">'
                . ($isAction ? 'Revert (' . $this->e($change['after_values']['undo'] ?? 'run the opposite action') . ')' : ($isBatch ? 'Revert (put every row back)' : (($change['after_values']['method'] ?? '') === 'DELETE' ? 'Revert (create the record again)' : 'Revert (put the old values back)'))) . '</button>';
            if ($isBatch && $this->getRequest()->getParam('conflicts')) {
                $buttons .= '<button name="action" value="revert_rest" type="submit">Revert the other rows, leave the changed ones as they are</button>';
            }
        }
        $store = $change['target_type'] === 'category_bulk' ? 'store view per row (see Name)'
            : ($change['store_id'] === null ? 'default scope' : 'store view ' . (int)$change['store_id']);
        $advice = '';
        foreach ($change['status'] === 'pending' ? $this->changes->reviewWarnings($change) : [] as $w) {
            $advice .= '<p style="color:#a00;font-weight:bold">' . $this->e($w) . '</p>';
        }

        return $this->page('Review AI change', $messages
            . '<h1>Change proposed by AI</h1>'
            . '<p><span class="st ' . $this->e($change['status']) . '">' . $this->e($change['status']) . '</span> '
            . $this->e($change['target_label']) . ($isAction ? '' : ' — ' . $this->e($store)) . '</p>'
            . '<p style="color:#666">Proposed ' . $this->e($change['created_at']) . ' by admin #' . (int)$change['admin_user_id']
            . ' via ' . $this->e($change['client_id']) . ' (' . $this->e($change['tool']) . ')'
            . ($change['decided_via'] ? '; decided via ' . $this->e($change['decided_via']) . ' by admin #' . (int)$change['decided_by'] . ' at ' . $this->e($change['decided_at']) : '') . '</p>'
            . ($change['reason'] ? '<p><b>Reason given by the assistant:</b> ' . $this->e($change['reason']) . '</p>' : '')
            . (in_array($change['status'], ['applying', 'reverting'], true)
                ? '<p style="color:#a00">' . ($change['status'] === 'applying' ? 'Being applied' : 'Being reverted') . ' right now. If this does not finish within an hour, it is marked failed: the outcome is then unknown and must be checked by hand.</p>' : '')
            . ($change['error'] ? '<p style="color:' . ($change['status'] === 'reverted' ? '#555' : '#a00') . '">' . $this->e($change['error']) . '</p>' : '')
            . $advice
            . ($isAction ? $this->actionBlock($change) : '')
            . ($isBatch ? $this->batchBlock($change, $uuid) : '')
            . ($isAction || $isBatch ? '' : ($change['target_type'] === 'api_call'
                ? '<p><b>This is a REST API call.</b> It runs as the approving admin, with the route\'s own permission. ' . $this->e($change['after_values']['undo'] ?? 'There is no automatic undo.') . '</p>'
                    . $this->apiBlock($change['after_values'])
                    . '<table><tr><th style="width:18%">Call</th><td><b>' . $this->e($change['after_values']['method'] ?? '') . ' ' . $this->e($change['after_values']['path'] ?? '') . '</b></td></tr>'
                    . (!empty($change['before_values']['body']) ? '<tr><th>' . ($change['status'] === 'pending' ? 'Now' : 'Before') . '</th><td><div class="pre">' . $this->e($change['before_values']['body']) . '</div></td></tr>' : '')
                    . '<tr><th>Body</th><td><div class="pre">' . $this->e($change['after_values']['body'] ?? '') . '</div></td></tr>'
                    . (!empty($change['result']) ? '<tr><th>Result</th><td><div class="pre">' . $this->e($change['result']) . '</div></td></tr>' : '') . '</table>'
                : '<table><tr><th style="width:18%">Field</th><th>' . ($change['status'] === 'pending' ? 'Now' : 'Before') . '</th><th>' . ($change['status'] === 'pending' ? 'After approval' : 'After') . '</th></tr>' . $diff . '</table>'))
            . ($buttons ? '<form method="post" style="margin-top:1.2em" action="' . $this->e($this->getUrl('*/*/view', ['_query' => ['id' => $uuid]])) . '">'
                . '<input type="hidden" name="form_key" value="' . $this->e($this->formKey->getFormKey()) . '">' . $buttons . '</form>'
                . '<p style="color:#666">' . ($isBatch
                    ? ($change['status'] === 'pending'
                        ? 'Before applying, the store checks every row: if any row was changed since the proposal, nothing is applied and the rows are listed. If a write fails part-way, the rows already written are put back.'
                        : 'Before reverting, the store checks every row. If some rows were changed after approval, nothing is reverted and they are listed; you can then revert the other rows and leave those as they are.')
                    : ($isAction
                    ? ($change['status'] === 'pending'
                        ? (isset($change['after_values']['increment_id'])
                            ? 'Magento checks again at approval that the action is still possible on the order as it is then.'
                            : 'The store checks again at approval that this is still possible.')
                        : (isset($change['after_values']['increment_id'])
                            ? 'Before reverting, Magento checks that the opposite action is still possible on the order.'
                            : 'Before reverting, the store checks that it can still be undone cleanly; if not, nothing is changed and the reason is shown.'))
                    : ($change['status'] === 'pending'
                    ? 'Before applying, the store checks that nobody changed these fields since the proposal.'
                    : 'Before reverting, the store checks that nobody changed these fields after approval.'))) . '</p>' : ''));
    }

    private const BATCH_PAGE = 100;

    /**
     * A bulk change: one compact line per field per row (ref, name, field, before, after), 100 rows per page.
     */
    private function batchBlock(array $change, string $uuid): string
    {
        $rows = $change['after_values']['rows'];
        $before = [];
        foreach ($change['before_values']['rows'] ?? [] as $row) {
            $before[(string)$row['ref']] = $row['values'];
        }
        $pages = max(1, (int)ceil(count($rows) / self::BATCH_PAGE));
        $page = min($pages, max(1, (int)$this->getRequest()->getParam('p', 1)));
        $fields = [];
        foreach ($rows as $row) {
            $fields += array_fill_keys(array_keys($row['values']), true);
        }
        $html = '<p><b>' . count($rows) . ' rows</b> in one change. Fields: <b>' . $this->e(implode(', ', array_keys($fields))) . '</b>. '
            . 'One approval applies all of them; one Revert puts all of them back.</p>';
        $left = $change['result'] ? (array)(json_decode((string)$change['result'], true)['left_unchanged'] ?? []) : [];
        if ($left) {
            $html .= '<p style="color:#a00">Not reverted (changed after approval): ' . $this->e(implode('; ', $left)) . '</p>';
        }
        $now = $change['status'] === 'pending' ? 'Now' : 'Before';
        $html .= '<table><tr><th style="width:14%">Ref</th><th style="width:26%">Name</th><th style="width:14%">Field</th><th>' . $now . '</th><th>After</th></tr>';
        foreach (array_slice($rows, ($page - 1) * self::BATCH_PAGE, self::BATCH_PAGE) as $row) {
            $ref = (string)$row['ref'];
            $inherits = $change['target_type'] === 'category_bulk' && str_contains($ref, '@');
            $first = true;
            $span = count($row['values']);
            foreach ($row['values'] as $field => $after) {
                $old = $before[$ref][$field] ?? null;
                $risks = is_string($after) ? \Scandiweb\Mcp\Model\Change\HtmlRisk::scan($after, is_string($old) ? $old : null) : [];
                $html .= '<tr>' . ($first ? '<td rowspan="' . $span . '"><b>' . $this->e($ref) . '</b></td><td rowspan="' . $span . '">' . $this->e($row['label'] ?? '') . '</td>' : '')
                    . '<td>' . $this->e($field) . ($risks ? '<p style="color:#a00;font-weight:bold">Adds ' . $this->e(implode(', ', $risks)) . '</p>' : '') . '</td>'
                    . '<td>' . $this->cell($old, $inherits) . '</td><td>' . $this->cell($after, $inherits) . '</td></tr>';
                $first = false;
            }
        }
        $html .= '</table>';
        if ($pages > 1) {
            $links = [];
            for ($i = 1; $i <= $pages; $i++) {
                $links[] = $i === $page ? '<b>' . $i . '</b>'
                    : '<a href="' . $this->e($this->getUrl('*/*/view', ['_query' => ['id' => $uuid, 'p' => $i]])) . '">' . $i . '</a>';
            }
            $html .= '<p>Page ' . implode(' · ', $links) . ' (' . self::BATCH_PAGE . ' rows per page)</p>';
        }
        return $html;
    }

    /** Long text folds; long HTML shows its plain text first (Page Builder starts with a <style> block). */
    private function cell(mixed $value, bool $inherits = false): string
    {
        if (is_string($value) && mb_strlen($value) > 120) {
            $summary = $value !== strip_tags($value) ? '[HTML] ' . PageBuilderHtml::plainText($value) : $value;
            return '<details><summary>' . $this->e(mb_substr($summary, 0, 120)) . '…</summary><div class="pre">' . $this->e($value) . '</div></details>';
        }
        return $this->value($value, $inherits);
    }

    /** A config value: null is "not set at this scope" (inherited), which differs from an empty value. */
    private function configValue(mixed $value): string
    {
        return match ($value) {
            null => '<i style="color:#666">Not set here (inherited from the parent scope)</i>',
            '' => '<i style="color:#666">Empty value</i>',
            default => $this->e($value),
        };
    }

    /** In a store view, null is "Use Default Value": the store shows the All Store Views value. */
    private function value(mixed $value, bool $inherits): string
    {
        return $inherits && ($value === null || $value === '') ? '<i style="color:#666">Use Default Value (All Store Views)</i>' : $this->e($value);
    }

    /** What a REST call will do and its warnings (proposals made before 2.4 have neither). */
    private function apiBlock(array $v): string
    {
        $html = '';
        foreach ((array)($v['warnings'] ?? []) as $w) {
            $html .= '<p style="color:#a00;font-weight:bold">' . $this->e($w) . '</p>';
        }
        $lines = '';
        foreach ((array)($v['what_happens'] ?? []) as $line) {
            $lines .= '<li>' . $this->e($line) . '</li>';
        }
        return $html . ($lines ? '<ul>' . $lines . '</ul>' : '');
    }

    /**
     * A one-way action (e.g. an order action): what it is, what it will do, and whether it can be undone.
     */
    private function actionBlock(array $change): string
    {
        $v = $change['after_values'];
        $oneWay = !$this->changes->canRevert($change);
        $lines = '';
        foreach ((array)$v['what_happens'] as $line) {
            $lines .= '<li>' . $this->e($line) . '</li>';
        }
        $params = array_diff_key((array)($v['params'] ?? []), ['notify_customer' => 1]);
        $warnings = '';
        foreach ((array)($v['warnings'] ?? []) as $w) {
            $warnings .= '<p style="color:#a00;font-weight:bold">' . $this->e($w) . '</p>';
        }
        return ($oneWay ? '<p style="color:#a00;font-weight:bold">One-way action: this cannot be undone once approved.</p>'
                : '<p><b>Can be reverted</b> after approval (Revert ' . $this->e($v['undo'] ?? 'runs the opposite action') . ').</p>')
            . $warnings
            . '<table>'
            . (isset($v['increment_id']) ? '<tr><th style="width:18%">Order</th><td><b>#' . $this->e($v['increment_id']) . '</b></td></tr>' : '')
            . (isset($v['rule_id']) ? '<tr><th style="width:18%">Rule</th><td><b>#' . (int)$v['rule_id'] . '</b></td></tr>' : '')
            . '<tr><th style="width:18%">Action</th><td><b>' . $this->e($change['target_label']) . '</b></td></tr>'
            . '<tr><th>What will happen</th><td><ul style="margin:0;padding-left:1.2em">' . $lines . '</ul></td></tr>'
            . ($params ? '<tr><th>Details</th><td><div class="pre">' . $this->e((string)json_encode($params, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</div></td></tr>' : '')
            . (!empty($change['result']) ? '<tr><th>Result</th><td><div class="pre">' . $this->e($change['result']) . '</div></td></tr>' : '')
            . '</table>';
    }
}
