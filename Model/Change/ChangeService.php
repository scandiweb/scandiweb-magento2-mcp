<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\Change;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Model\Acl\AdminScope;
use Scandiweb\Mcp\Model\Acl\ChangeScope;
use Scandiweb\Mcp\Model\Acl\RoleScope;
use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;
use Scandiweb\Mcp\Model\Privacy\UnknownFields;
use Scandiweb\Mcp\Model\Catalog\SingleStoreView;
use Scandiweb\Mcp\Model\Change\Target\CategoryRowTarget;
use Scandiweb\Mcp\Model\Clock;
use Scandiweb\Mcp\Model\Telemetry\Policy;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

/**
 * Writes never happen when the AI asks. The AI proposes; a human approves; only then the change is applied,
 * after checking that nobody changed the same fields in the meantime. Changed values can be put back;
 * actions (e.g. REST calls) only where their target says so.
 */
class ChangeService
{
    public const TTL = 7 * 86400;
    private const MAX_TEXT = 65000;
    private const DIFF_BEFORE_MAX = 1500;
    /** before_values and after_values are MEDIUMTEXT columns holding JSON. */
    private const MAX_STORED = 16777215;

    public function __construct(
        private readonly ChangeRepository $repository,
        private readonly TargetPool $targets,
        private readonly AuthorizationInterface $authorization,
        private readonly BackendUrl $backendUrl,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly Policy $policy,
        private readonly AdminScope $adminScope,
        private readonly ChangeScope $changeScope,
        private readonly SensitiveDataScrubber $scrubber,
        private readonly SingleStoreView $singleStoreView,
        private readonly PiiMasker $pii
    ) {
    }

    /**
     * @param array<string, mixed> $changes field => new value
     */
    public function propose(array $identity, string $tool, string $type, string $ref, ?int $storeId, array $changes, ?string $reason): array
    {
        $target = $this->target($type);
        $fields = $target->getFields();
        if ($unknown = array_diff(array_keys($changes), array_keys($fields))) {
            throw new LocalizedException(__('These fields cannot be changed: %1. Allowed: %2.', implode(', ', $unknown), implode(', ', array_keys($fields))));
        }
        [$storeId, $storeNote] = $this->singleStoreView->resolve($storeId);
        $this->assertScope($target, $this->adminScope->forAdmin((int)$identity['admin_user_id']), $ref, $storeId, $changes);
        $current = $target->load($ref, $storeId);
        [$before, $after, $warnings] = $this->diffRow($target, $fields, $current['values'], $changes, $ref, $storeId);
        if ($storeNote) {
            array_unshift($warnings, $storeNote);
        }
        foreach ($this->repository->pendingFor($type, $ref, $storeId) as $other) {
            if ($same = array_intersect(array_keys($after), array_keys((array)$other['after_values']))) {
                $warnings[] = sprintf('Change %s, still pending, also changes %s. Whichever is approved second will be refused as stale or overwrite it; reject the one that is not wanted.',
                    $other['uuid'], implode(', ', $same));
            }
        }
        if (!$after) {
            throw new LocalizedException(__('Nothing would change: the values are already like that.'));
        }
        $this->assertStorable([$before], [$after], false);
        $uuid = $this->repository->insert([
            'client_id' => (string)$identity['client_id'],
            'admin_user_id' => (int)$identity['admin_user_id'],
            'tool' => $tool,
            'target_type' => $type,
            'target_ref' => $ref,
            'store_id' => $storeId,
            'target_label' => mb_substr($current['label'], 0, 255),
            'before_values' => $before,
            'after_values' => $after,
            'reason' => $reason !== null ? mb_substr($reason, 0, 2000) : null,
            'expires_at' => $this->clock->now() + self::TTL,
        ]);
        $result = $this->present($this->repository->get($uuid));
        if ($warnings) {
            $result['warnings'] = $warnings;
        }
        return $result;
    }

    /**
     * An action proposal (e.g. a REST call). Nothing runs until approval.
     */
    public function proposeAction(array $identity, string $tool, string $type, string $ref, string $label, array $payload, ?string $reason, array $before = []): array
    {
        $this->assertScope($this->target($type), $this->adminScope->forAdmin((int)$identity['admin_user_id']), $ref, null, $payload);
        $uuid = $this->repository->insert([
            'client_id' => (string)$identity['client_id'],
            'admin_user_id' => (int)$identity['admin_user_id'],
            'tool' => $tool,
            'target_type' => $type,
            'target_ref' => mb_substr($ref, 0, 255),
            'store_id' => null,
            'target_label' => mb_substr($label, 0, 255),
            'before_values' => $before,
            'after_values' => $payload,
            'reason' => $reason !== null ? mb_substr($reason, 0, 2000) : null,
            'expires_at' => $this->clock->now() + self::TTL,
        ]);
        return $this->present($this->repository->get($uuid));
    }

    /**
     * Many rows of the same kind in one proposal (e.g. 500 product prices). Every row is validated, checked and
     * diffed exactly like a single change; one bad row refuses the whole proposal, rows that would not change are skipped.
     *
     * @param array<int, array{ref: string, changes: array<string, mixed>}> $rows
     */
    public function proposeBatch(array $identity, string $tool, string $type, ?int $storeId, array $rows, ?string $reason): array
    {
        $target = $this->target($type);
        if (!$target instanceof BatchTargetInterface) {
            throw new LocalizedException(__('%1 is not a batch change type.', $type));
        }
        if (!$rows) {
            throw new LocalizedException(__('No rows given.'));
        }
        if (count($rows) > BatchTargetInterface::MAX_ROWS) {
            throw new LocalizedException(__('At most %1 rows per proposal; split it.', BatchTargetInterface::MAX_ROWS));
        }
        $rowTarget = $target->getRowTarget();
        $fields = $rowTarget->getFields();
        [$storeId, $storeNote] = $this->singleStoreView->resolve($storeId);
        if ($rowTarget instanceof CategoryRowTarget) {
            $merged = [];
            $conflicts = [];
            foreach ($rows as $row) {
                [$categoryId, $rowStore] = CategoryRowTarget::parse((string)$row['ref']);
                if ($this->singleStoreView->applies($rowStore)) {
                    $row['ref'] = CategoryRowTarget::ref($categoryId, 0);
                    $storeNote ??= SingleStoreView::warning($rowStore);
                    // A store-view row and an All Store Views row for the same category are one value here: merge them.
                    if (isset($merged[$row['ref']])) {
                        foreach ((array)$row['changes'] as $field => $value) {
                            $have = $merged[$row['ref']]['changes'];
                            if (array_key_exists($field, $have) && $have[$field] !== $value) {
                                $conflicts[] = sprintf('%s: %s is given twice with different values (store view %d and All Store Views are the same value on a one-store-view store)', $row['ref'], $field, $rowStore);
                            }
                        }
                        $merged[$row['ref']]['changes'] += (array)$row['changes'];
                        continue;
                    }
                }
                if (isset($merged[$row['ref']]) && !$this->singleStoreView->applies($rowStore) && $rowStore === 0 && isset($merged[$row['ref']]['mapped'])) {
                    foreach ((array)$row['changes'] as $field => $value) {
                        if (array_key_exists($field, $merged[$row['ref']]['changes']) && $merged[$row['ref']]['changes'][$field] !== $value) {
                            $conflicts[] = sprintf('%s: %s is given twice with different values (a store view and All Store Views are the same value on a one-store-view store)', $row['ref'], $field);
                        }
                    }
                    $merged[$row['ref']]['changes'] = (array)$row['changes'] + $merged[$row['ref']]['changes'];
                    continue;
                }
                if (isset($merged[$row['ref']])) {
                    $merged[$row['ref'] . '#' . count($merged)] = $row; // a real duplicate: reported as "listed twice" below
                    continue;
                }
                $row['mapped'] = $this->singleStoreView->applies($rowStore) ? true : null;
                $merged[$row['ref']] = $row;
            }
            if ($conflicts) {
                throw new LocalizedException(__('Nothing was proposed: %1', $this->listSome($conflicts)));
            }
            $rows = array_values(array_map(static function (array $row): array {
                unset($row['mapped']);
                return $row;
            }, $merged));
        }
        $scope = $this->adminScope->forAdmin((int)$identity['admin_user_id']);
        $seen = [];
        $errors = [];
        $warnings = [];
        $unchanged = [];
        $before = [];
        $after = [];
        $changedFields = [];
        foreach ($rows as $row) {
            $ref = (string)$row['ref'];
            if (isset($seen[$ref])) {
                $errors[] = sprintf('%s: listed twice', $ref);
                continue;
            }
            $seen[$ref] = true;
            try {
                if ($unknown = array_diff(array_keys($row['changes']), array_keys($fields))) {
                    throw new LocalizedException(__('these fields cannot be changed: %1', implode(', ', $unknown)));
                }
                $this->assertScope($rowTarget, $scope, $ref, $storeId, $row['changes']);
                $current = $rowTarget->load($ref, $storeId);
                [$old, $new, $rowWarnings] = $this->diffRow($rowTarget, $fields, $current['values'], $row['changes'], $ref, $storeId);
            } catch (LocalizedException $e) {
                $errors[] = sprintf('%s: %s', $ref, rtrim((string)$e->getMessage(), '.'));
                continue;
            }
            if (!$new) {
                $unchanged[] = $ref;
                continue;
            }
            foreach ($rowWarnings as $w) {
                $warnings[] = sprintf('%s: %s', $ref, $w);
            }
            $before[] = ['ref' => $ref, 'values' => $old];
            $after[] = ['ref' => $ref, 'label' => mb_substr($current['label'], 0, 120), 'values' => $new];
            $changedFields += array_fill_keys(array_keys($new), true);
        }
        if ($errors) {
            throw new LocalizedException(__('Nothing was proposed: %1 of %2 rows are invalid. %3', count($errors), count($rows), $this->listSome($errors)));
        }
        if (!$after) {
            throw new LocalizedException(__('Nothing would change: the values are already like that.'));
        }
        $this->assertStorable(array_column($before, 'values'), array_column($after, 'values'), true);
        $fieldList = implode(', ', array_keys($changedFields));
        $uuid = $this->repository->insert([
            'client_id' => (string)$identity['client_id'],
            'admin_user_id' => (int)$identity['admin_user_id'],
            'tool' => $tool,
            'target_type' => $type,
            'target_ref' => mb_substr(sprintf('%d %s', count($after), $target->getRowNoun()), 0, 255),
            'store_id' => $storeId,
            'target_label' => mb_substr(sprintf('%d %s: %s', count($after), $target->getRowNoun(), $fieldList), 0, 255),
            'before_values' => ['rows' => $before],
            'after_values' => ['batch' => true, 'rows' => $after],
            'reason' => $reason !== null ? mb_substr($reason, 0, 2000) : null,
            'expires_at' => $this->clock->now() + self::TTL,
        ]);
        $result = $this->present($this->repository->get($uuid));
        if ($storeNote) {
            array_unshift($warnings, $storeNote);
        }
        if ($unchanged) {
            $result['skipped_unchanged'] = ['count' => count($unchanged), 'refs' => array_slice($unchanged, 0, 50)];
        }
        if ($warnings) {
            $result['warnings'] = array_slice($warnings, 0, 30);
            if (count($warnings) > 30) {
                $result['warnings'][] = sprintf('… and %d more warnings.', count($warnings) - 30);
            }
        }
        return $result;
    }

    /**
     * @param string $via "admin" or "chat"
     */
    public function approve(string $uuid, int $approverId, string $via): array
    {
        $change = $this->pending($uuid);
        if ($this->policy->isDisabled()) {
            throw new LocalizedException(__('Applying AI changes is paused (set by scandiweb).'));
        }
        if ($this->policy->isReadOnly()) {
            throw new LocalizedException(__('Applying AI changes is paused: %1', $this->policy->readOnlyReason()));
        }
        $target = $this->target($change['target_type']);
        $this->assertAllowed($target, $change['after_values'], $change['target_ref']);
        $this->assertChangeInScope($target, $change, $this->adminScope->forAdmin($approverId));
        if (!$this->repository->transition($uuid, 'pending', 'applying')) {
            throw new LocalizedException(__('This change was already decided.'));
        }
        $decision = ['decided_by' => $approverId, 'decided_via' => $via, 'decided_at' => gmdate('Y-m-d H:i:s', $this->clock->now())];
        try {
            if ($target instanceof ActionTargetInterface) {
                $output = $target->execute($this->withBefore($change));
                $decision['result'] = mb_substr((string)json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 1000000);
            } elseif ($target instanceof BatchTargetInterface) {
                $this->applyBatch($target, $change);
            } else {
                $this->assertUnchanged($target, $change, $change['before_values'], 'since it was proposed', 'Nothing was applied; propose the change again.');
                $target->apply($change['target_ref'], $change['store_id'], $change['after_values']);
                if ($target instanceof NotingTargetInterface && ($note = $target->lastNote())) {
                    $decision['result'] = (string)json_encode(['note' => $note], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
        } catch (\Throwable $e) {
            $message = $this->failure($e);
            $this->repository->transition($uuid, 'applying', 'failed', $decision + ['error' => $message]);
            throw new LocalizedException(__('Not applied: %1', $message));
        }
        $this->repository->transition($uuid, 'applying', 'applied', $decision);
        return $this->present($this->repository->get($uuid));
    }

    public function reject(string $uuid, int $approverId, string $via): array
    {
        $change = $this->pending($uuid);
        $this->assertChangeInScope($this->target($change['target_type']), $change, $this->adminScope->forAdmin($approverId));
        $decision = ['decided_by' => $approverId, 'decided_via' => $via, 'decided_at' => gmdate('Y-m-d H:i:s', $this->clock->now())];
        if (!$this->repository->transition($uuid, 'pending', 'rejected', $decision)) {
            throw new LocalizedException(__('This change was already decided.'));
        }
        return $this->present($this->repository->get($uuid));
    }

    /**
     * Puts the "before" values back, if nobody changed those fields after the change was applied.
     */
    /**
     * @param bool $skipConflicts batches only: revert the rows nobody changed after approval and leave the others
     */
    public function revert(string $uuid, int $adminId, bool $skipConflicts = false): array
    {
        $change = $this->repository->get($uuid) ?? throw new LocalizedException(__('No such change.'));
        if ($change['status'] !== 'applied') {
            throw new LocalizedException(__('Only applied changes can be reverted (this one is %1).', $change['status']));
        }
        $target = $this->target($change['target_type']);
        $this->assertChangeInScope($target, $change, $this->adminScope->forAdmin($adminId));
        if ($target instanceof RevertibleActionTargetInterface && $target->isRevertible($change['after_values'])) {
            return $this->revertAction($target, $uuid, $change, $adminId);
        }
        if ($target instanceof ActionTargetInterface) {
            throw new LocalizedException(__($change['target_type'] === 'api_call'
                ? 'This API call has no automatic undo. Reverse it with another call (for example DELETE of what was created).'
                : 'This action cannot be undone.'));
        }
        $this->assertAllowed($target, [], $change['target_ref']);
        if ($target instanceof BatchTargetInterface) {
            return $this->revertBatch($target, $uuid, $change, $adminId, $skipConflicts);
        }
        $this->assertUnchanged($target, $change, $change['after_values'], 'after it was applied', 'Nothing was reverted; check the current value and fix it by hand if needed.');
        if (!$this->repository->transition($uuid, 'applied', 'reverting')) {
            throw new LocalizedException(__('This change is being reverted already.'));
        }
        try {
            $target->apply($change['target_ref'], $change['store_id'], $change['before_values']);
        } catch (\Throwable $e) {
            $this->repository->transition($uuid, 'reverting', 'applied');
            throw new LocalizedException(__('Revert failed: %1', $this->failure($e)));
        }
        $note = $target instanceof NotingTargetInterface && ($n = $target->lastNote()) ? ' ' . $n : '';
        $this->repository->transition($uuid, 'reverting', 'reverted', ['error' => 'Reverted by admin ' . $adminId . ' at ' . gmdate('Y-m-d H:i:s', $this->clock->now()) . '.' . $note]);
        return $this->present($this->repository->get($uuid));
    }

    /**
     * Target warnings for the review page (HTML risks are shown per field there). Never throws: a row that cannot be
     * loaded any more is reported by the conflict check at approval.
     *
     * @return string[]
     */
    public function reviewWarnings(array $change): array
    {
        $target = $this->targets->get($change['target_type']);
        $batch = $target instanceof BatchTargetInterface && !empty($change['after_values']['batch']);
        $rowTarget = $batch ? $target->getRowTarget() : $target;
        if (!$rowTarget instanceof AdvisingTargetInterface) {
            return [];
        }
        $rows = $batch ? $change['after_values']['rows']
            : [['ref' => $change['target_ref'], 'values' => $change['after_values']]];
        $before = [];
        foreach ($batch ? $change['before_values']['rows'] ?? [] : [] as $row) {
            $before[(string)$row['ref']] = $row['values'];
        }
        $warnings = [];
        foreach ($rows as $row) {
            $ref = (string)$row['ref'];
            try {
                $found = $rowTarget->advise($ref, $change['store_id'], $batch ? ($before[$ref] ?? []) : $change['before_values'], (array)$row['values']);
            } catch (\Exception) {
                continue;
            }
            foreach ($found as $w) {
                $warnings[] = $batch ? sprintf('%s: %s', $row['label'] ?? $ref, $w) : $w;
            }
        }
        return $warnings;
    }

    /**
     * Whether Revert is offered for this change.
     */
    public function canRevert(array $change): bool
    {
        $target = $this->targets->get($change['target_type']);
        if ($target instanceof RevertibleActionTargetInterface) {
            return $target->isRevertible($change['after_values']);
        }
        return $target !== null && !$target instanceof ActionTargetInterface;
    }

    /** An action that recorded the old values gets them as "_before". */
    private function withBefore(array $change): array
    {
        return $change['after_values'] + ($change['before_values'] ? ['_before' => $change['before_values']] : []);
    }

    private function applyBatch(BatchTargetInterface $target, array $change): void
    {
        $rowTarget = $target->getRowTarget();
        $conflicts = $this->batchConflicts($rowTarget, $change['store_id'], $change['before_values']['rows']);
        if ($conflicts) {
            throw new LocalizedException(__('%1 rows were changed by someone else since it was proposed: %2 Nothing was applied; propose the change again.', count($conflicts), $this->listSome($conflicts)));
        }
        $values = [];
        foreach ($change['after_values']['rows'] as $row) {
            $values[(string)$row['ref']] = $row['values'];
        }
        try {
            $target->applyRows($values, $change['store_id']);
        } catch (\Throwable $e) {
            // A failure part-way must not leave half a batch: put every row back (rows not yet written are no-ops).
            $this->restoreRows($target, $change['store_id'], $change['before_values']['rows']);
            throw $e;
        }
    }

    private function revertBatch(BatchTargetInterface $target, string $uuid, array $change, int $adminId, bool $skipConflicts): array
    {
        $rowTarget = $target->getRowTarget();
        $conflicts = $this->batchConflicts($rowTarget, $change['store_id'], $change['after_values']['rows']);
        $total = count($change['before_values']['rows']);
        if ($conflicts && !$skipConflicts) {
            throw new BatchConflictException(__(
                '%1 of %2 rows were changed by someone else after it was applied: %3 Nothing was reverted. You can revert the other %4 rows and leave these as they are now.',
                count($conflicts), $total, $this->listSome($conflicts), $total - count($conflicts)
            ));
        }
        $rows = array_values(array_filter($change['before_values']['rows'], fn($r) => !isset($conflicts[(string)$r['ref']])));
        if (!$rows) {
            throw new LocalizedException(__('Every row was changed after it was applied; nothing to revert.'));
        }
        if (!$this->repository->transition($uuid, 'applied', 'reverting')) {
            throw new LocalizedException(__('This change is being reverted already.'));
        }
        $values = [];
        foreach ($rows as $row) {
            $values[(string)$row['ref']] = $row['values'];
        }
        try {
            $target->applyRows($values, $change['store_id']);
        } catch (\Throwable $e) {
            $message = $this->failure($e);
            $refs = array_keys($values);
            $approved = array_values(array_filter($change['after_values']['rows'], fn($r) => in_array((string)$r['ref'], $refs, true)));
            if (!$this->restoreRows($target, $change['store_id'], $approved)) {
                $this->repository->transition($uuid, 'reverting', 'failed', ['error' => sprintf(
                    'Revert failed part-way (%s) and putting the rows back failed too. Check these rows by hand: %s',
                    rtrim($message, '.'), $this->listSome($refs)
                )]);
                throw new LocalizedException(__('Revert failed part-way and the rows could not be put back. Check these rows by hand: %1', $this->listSome($refs)));
            }
            $this->repository->transition($uuid, 'reverting', 'applied');
            throw new LocalizedException(__('Revert failed: %1 Nothing was reverted.', rtrim($message, '.') . '.'));
        }
        $note = sprintf('Reverted %d of %d rows by admin %d at %s.', count($rows), $total, $adminId, gmdate('Y-m-d H:i:s', $this->clock->now()));
        $extra = ['error' => $note];
        if ($conflicts) {
            $extra['error'] .= ' Left as they were (changed after approval): ' . $this->listSome($conflicts);
            $extra['result'] = (string)json_encode(['reverted_rows' => count($rows), 'left_unchanged' => array_values($conflicts)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $this->repository->transition($uuid, 'reverting', 'reverted', $extra);
        return $this->present($this->repository->get($uuid));
    }

    /**
     * Rows whose current value is no longer the expected one (or that no longer exist).
     *
     * @return array<string, string> ref => "ref (fields)"
     */
    private function batchConflicts(TargetInterface $rowTarget, ?int $storeId, array $rows): array
    {
        $fields = $rowTarget->getFields();
        $conflicts = [];
        foreach ($rows as $row) {
            $ref = (string)$row['ref'];
            try {
                $now = $rowTarget->load($ref, $storeId)['values'];
            } catch (LocalizedException) {
                $conflicts[$ref] = sprintf('%s (no longer exists)', $ref);
                continue;
            }
            $changed = [];
            foreach ($row['values'] as $field => $value) {
                if (!isset($fields[$field]) || !$this->same($this->normalise($fields[$field], $now[$field] ?? null, $field, true), $value)) {
                    $changed[] = $field;
                }
            }
            if ($changed) {
                $conflicts[$ref] = sprintf('%s (%s)', $ref, implode(', ', $changed));
            }
        }
        return $conflicts;
    }

    private function restoreRows(BatchTargetInterface $target, ?int $storeId, array $rows): bool
    {
        $values = [];
        foreach ($rows as $row) {
            $values[(string)$row['ref']] = $row['values'];
        }
        try {
            $target->applyRows($values, $storeId);
            return true;
        } catch (\Throwable $e) {
            $this->logError($e);
            return false;
        }
    }

    /**
     * Refuses a proposal whose JSON would not fit its column, naming the field that holds the most text.
     */
    private function assertStorable(array $before, array $after, bool $batch): void
    {
        foreach ([$before, $after] as $rows) {
            if (strlen((string)json_encode($rows, JSON_UNESCAPED_UNICODE)) <= self::MAX_STORED) {
                continue;
            }
            $sizes = [];
            foreach ($rows as $values) {
                foreach ($values as $field => $value) {
                    $sizes[$field] = ($sizes[$field] ?? 0) + strlen((string)json_encode($value, JSON_UNESCAPED_UNICODE));
                }
            }
            arsort($sizes);
            throw new LocalizedException(__(
                '"%1" holds too much text (%2 MB) to keep for review and Revert. %3',
                array_key_first($sizes),
                round((float)reset($sizes) / 1048576, 1),
                $batch ? 'Propose fewer rows at a time.' : 'Change it in the admin.'
            ));
        }
    }

    /**
     * Validates and diffs one row the way propose() does a single change.
     *
     * @return array{0: array, 1: array, 2: string[]} before, after, warnings
     */
    private function diffRow(TargetInterface $target, array $fields, array $current, array $changes, string $ref, ?int $storeId): array
    {
        $before = [];
        $after = [];
        foreach ($changes as $field => $value) {
            if ($target instanceof ValidatingTargetInterface) {
                $value = $target->validateValue($field, $value);
            }
            $new = $this->normalise($fields[$field], $value, $field);
            $old = $this->normalise($fields[$field], $current[$field] ?? null, $field, true);
            if (!$this->same($old, $new)) {
                $before[$field] = $old;
                $after[$field] = $new;
            }
        }
        $warnings = [];
        if (!$after) {
            return [$before, $after, $warnings];
        }
        foreach ($after as $field => $value) {
            if ($fields[$field] === 'html' && ($risks = HtmlRisk::scan($value, $before[$field] ?? null))) {
                $warnings[] = sprintf('%s adds %s. This runs in the browser of everyone who views it; the approver must check it is intended.', $field, implode(', ', $risks));
            }
            if (preg_match('/^meta_(title|keyword|keywords|description)$/', (string)$field) && is_string($value) && preg_match('/<[a-z\/!][^>]*>/i', $value)) {
                $warnings[] = sprintf('%s contains HTML tags. Search engines and browser tabs show them as plain text; meta fields should be plain text.', $field);
            }
        }
        if ($target instanceof CheckingTargetInterface) {
            $resulting = [];
            foreach ($fields as $field => $kind) {
                $resulting[$field] = array_key_exists($field, $after)
                    ? $after[$field]
                    : $this->normalise($kind, $current[$field] ?? null, $field, true);
            }
            $warnings = array_merge($warnings, $target->check($resulting, $after));
        }
        if ($target instanceof AdvisingTargetInterface) {
            $warnings = array_merge($warnings, $target->advise($ref, $storeId, $before, $after));
        }
        return [$before, $after, $warnings];
    }

    private function listSome(array $items, int $max = 20): string
    {
        $items = array_values($items);
        $text = implode('; ', array_slice($items, 0, $max));
        return $text . (count($items) > $max ? sprintf(' … and %d more.', count($items) - $max) : '.');
    }

    private function revertAction(RevertibleActionTargetInterface $target, string $uuid, array $change, int $adminId): array
    {
        foreach ($target->getRevertAclResourcesFor($change['after_values']) as $resource) {
            if (!$this->authorization->isAllowed($resource)) {
                throw new LocalizedException(__('Your admin role does not have access to %1.', $resource));
            }
        }
        if (!$this->repository->transition($uuid, 'applied', 'reverting')) {
            throw new LocalizedException(__('This change is being reverted already.'));
        }
        try {
            $result = isset($change['result']) && $change['result'] !== null ? json_decode((string)$change['result'], true) : null;
            $out = $target->revertAction($this->withBefore($change), $result);
        } catch (\Throwable $e) {
            $this->repository->transition($uuid, 'reverting', 'applied');
            throw new LocalizedException(__('Revert failed: %1', $this->failure($e)));
        }
        $note = is_array($out) && !empty($out['note']) ? ' ' . $out['note'] : '';
        $this->repository->transition($uuid, 'reverting', 'reverted', ['error' => 'Reverted by admin ' . $adminId . ' at ' . gmdate('Y-m-d H:i:s', $this->clock->now()) . '.' . $note]);
        return $this->present($this->repository->get($uuid));
    }

    public function present(?array $change): array
    {
        if ($change === null) {
            throw new LocalizedException(__('No such change.'));
        }
        if (!$this->pii->canSeePii()) {
            $change = $this->withoutPersonalData($change);
        }
        $diff = [];
        if (!empty($change['after_values']['batch'])) {
            $diff = $this->batchDiff($change);
        }
        foreach (empty($change['after_values']['batch']) ? $change['after_values'] : [] as $field => $new) {
            $old = $change['before_values'][$field] ?? null;
            // Long old HTML would cost the AI thousands of tokens; the admin review shows it in full.
            if (is_string($old) && mb_strlen($old) > self::DIFF_BEFORE_MAX) {
                $old = mb_substr($old, 0, self::DIFF_BEFORE_MAX) . sprintf('… [%d characters in total; full text in the admin review]', mb_strlen($old));
            }
            $diff[$field] = ['before' => $old, 'after' => $new];
        }
        return [
            'change_id' => $change['uuid'],
            'status' => $change['status'],
            'target' => ['type' => $change['target_type'], 'ref' => $change['target_ref'], 'label' => $change['target_label'], 'store_id' => $change['store_id']],
            'diff' => $diff,
            'reason' => $change['reason'],
            'proposed_at' => $change['created_at'],
            'expires_at' => gmdate('Y-m-d H:i:s', $change['expires_at']),
            'decided_via' => $change['decided_via'] ?? null,
            'error' => $change['error'] ?? null,
            'result' => isset($change['result']) ? json_decode((string)$change['result'], true) : null,
            'review_url' => $this->backendUrl->getUrl('scandiweb_mcp/change/view', ['_nosecret' => true, '_query' => ['id' => $change['uuid']]]),
        ];
    }

    /**
     * A batch in chat: counts and the first rows; the full table is on the review page.
     */
    private function batchDiff(array $change): array
    {
        $before = [];
        foreach ($change['before_values']['rows'] ?? [] as $row) {
            $before[(string)$row['ref']] = $row['values'];
        }
        $rows = $change['after_values']['rows'];
        $fields = [];
        $sample = [];
        foreach ($rows as $i => $row) {
            $fields += array_fill_keys(array_keys($row['values']), true);
            if ($i < 20) {
                $line = [];
                foreach ($row['values'] as $field => $new) {
                    $old = $before[(string)$row['ref']][$field] ?? null;
                    $line[$field] = ['before' => $this->short($old), 'after' => $this->short($new)];
                }
                $sample[] = ['ref' => (string)$row['ref'], 'label' => $row['label'] ?? null, 'changes' => $line];
            }
        }
        return [
            'rows' => count($rows),
            'fields' => array_keys($fields),
            'first_rows' => $sample,
            'more_rows' => max(0, count($rows) - 20),
        ];
    }

    private function short(mixed $value): mixed
    {
        return is_string($value) && mb_strlen($value) > 200 ? mb_substr($value, 0, 200) . sprintf('… [%d characters]', mb_strlen($value)) : $value;
    }

    private function pending(string $uuid): array
    {
        $change = $this->repository->get($uuid) ?? throw new LocalizedException(__('No such change.'));
        if ($change['status'] !== 'pending') {
            throw new LocalizedException(__('This change is already %1; only pending changes can be approved or rejected.', $change['status']));
        }
        if ($change['expires_at'] < $this->clock->now()) {
            $this->repository->transition($uuid, 'pending', 'expired');
            throw new LocalizedException(__('This change has expired. Ask the assistant to propose it again.'));
        }
        return $change;
    }

    /**
     * Role scopes of the admin who decides: the change must stay inside the websites that admin may access.
     */
    public function assertChangeInScope(TargetInterface $target, array $change, RoleScope $scope): void
    {
        if ($target instanceof BatchTargetInterface && !empty($change['after_values']['batch'])) {
            foreach ($change['after_values']['rows'] as $row) {
                $this->assertScope($target->getRowTarget(), $scope, (string)$row['ref'], $change['store_id'], (array)$row['values']);
            }
            return;
        }
        $this->assertScope($target, $scope, (string)$change['target_ref'], $change['store_id'], (array)$change['after_values']);
    }

    /** Whether an admin limited by role scopes may see this change at all (admin grid and review page). */
    public function isVisibleTo(array $change, int $adminId): bool
    {
        $target = $this->targets->get($change['target_type']);
        if ($target === null) {
            return false;
        }
        // Seeing a change (with its before/after values) needs the same rights as approving it.
        try {
            $this->assertAllowed($target, (array)$change['after_values'], (string)$change['target_ref']);
        } catch (LocalizedException) {
            return false;
        }
        $scope = $this->adminScope->forAdmin($adminId);
        if (!$scope->isRestricted()) {
            return true;
        }
        try {
            $this->assertChangeInScope($target, $change, $scope);
            return true;
        } catch (LocalizedException) {
            return false;
        }
    }

    /**
     * The change as the current viewer may see it: personal data of customers and REST results are masked for a role
     * without the personal-data permission.
     */
    public function forViewer(array $change): array
    {
        return $this->authorization->isAllowed(PiiMasker::RESOURCE) ? $change : $this->withoutPersonalData($change);
    }

    private function withoutPersonalData(array $change): array
    {
        if (!str_starts_with((string)$change['target_type'], 'customer') && !in_array($change['target_type'], ['api_call', 'record', 'order_address'], true)) {
            return $change;
        }
        foreach (['before_values', 'after_values'] as $key) {
            $values = (array)$change[$key];
            // The REST body is stored as JSON text, where field names are not seen as keys.
            if (is_string($values['body'] ?? null) && is_array($body = json_decode($values['body'], true))) {
                $values['body'] = (string)json_encode(UnknownFields::hide($this->scrubber->scrub($body), $key === 'before_values'), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $change[$key] = (array)$this->scrubber->scrub($values);
        }
        if (!empty($change['result'])) {
            $decoded = json_decode((string)$change['result'], true);
            $change['result'] = (string)json_encode(UnknownFields::hide($this->scrubber->scrub($decoded), in_array($change['target_type'], ['api_call', 'record'], true)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $change['target_label'] = (string)$this->scrubber->scrub((string)$change['target_label']);
        return $change;
    }

    private function assertScope(TargetInterface $target, RoleScope $scope, string $ref, ?int $storeId, array $values): void
    {
        if ($scope->isDenied()) {
            throw new LocalizedException(__(AdminScope::DENIED_MESSAGE));
        }
        if (!$scope->isRestricted()) {
            return;
        }
        if ($target instanceof RoleScopedTargetInterface) {
            $target->assertInScope($scope, $ref, $storeId, $values);
            return;
        }
        $this->changeScope->assert($target->getType(), $scope, $ref, $storeId, $values);
    }

    private function assertAllowed(TargetInterface $target, array $payload = [], ?string $ref = null): void
    {
        $resources = match (true) {
            $target instanceof ActionTargetInterface => $target->requiredPermissionsFor($payload),
            $target instanceof ScopedAclTargetInterface && $ref !== null => $target->requiredPermissionsForRef($ref),
            default => [$target->requiredPermission()],
        };
        foreach ($resources as $resource) {
            if (!$this->authorization->isAllowed($resource)) {
                throw new LocalizedException(__('Your admin role does not have access to %1.', $resource));
            }
        }
    }

    private function assertUnchanged(TargetInterface $target, array $change, array $expected, string $when, string $outcome): void
    {
        $fields = $target->getFields();
        $now = $target->load($change['target_ref'], $change['store_id'])['values'];
        foreach ($expected as $field => $value) {
            if (!$this->same($this->normalise($fields[$field], $now[$field] ?? null, $field, true), $value)) {
                throw new LocalizedException(__('"%1" was changed by someone else %2. %3', $field, $when, __($outcome)));
            }
        }
    }

    private function target(string $type): TargetInterface
    {
        return $this->targets->get($type) ?? throw new LocalizedException(__('Unknown change type %1.', $type));
    }

    private function normalise(string $kind, mixed $value, string $field, bool $fromStore = false): mixed
    {
        if ($value === null || ($value === '' && $kind !== 'config')) {
            if (!$fromStore && $kind === 'string') {
                throw new LocalizedException(__('%1 cannot be empty.', $field));
            }
            return null;
        }
        switch ($kind) {
            case 'price':
                if (!is_numeric($value) || (float)$value < 0) {
                    throw new LocalizedException(__('%1 must be a number >= 0.', $field));
                }
                return round((float)$value, 4);
            case 'number':
                if (!is_numeric($value)) {
                    throw new LocalizedException(__('%1 must be a number.', $field));
                }
                return round((float)$value, 4);
            case 'option':
                return (string)$value;
            case 'bool':
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);
            case 'date':
                if (!$fromStore && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$value)) {
                    throw new LocalizedException(__('%1 must be YYYY-MM-DD.', $field));
                }
                return substr((string)$value, 0, 10);
            default:
                $value = (string)$value;
                if (!$fromStore && mb_strlen($value) > self::MAX_TEXT) {
                    throw new LocalizedException(__('%1 is too long.', $field));
                }
                return $value;
        }
    }

    private function same(mixed $a, mixed $b): bool
    {
        if (is_float($a) || is_float($b)) {
            return $a !== null && $b !== null && abs((float)$a - (float)$b) < 0.00005;
        }
        return $a === $b;
    }

    /**
     * What the admin and the AI see when Magento throws: the message itself (personal data scrubbed, never a trace);
     * the full exception goes to the log under the ref.
     */
    private function failure(\Throwable $e): string
    {
        if ($e instanceof LocalizedException) {
            return (string)$this->scrubber->scrub($e->getMessage());
        }
        $message = trim(strtok($e->getMessage(), "\n") ?: '');
        $message = mb_substr((string)$this->scrubber->scrub($message), 0, 500);
        return sprintf('Internal error%s (ref %s)', $message !== '' ? ': ' . $message : '', $this->logError($e));
    }

    private function logError(\Throwable $e): string
    {
        $ref = bin2hex(random_bytes(4));
        $this->logger->error(sprintf('MCP change failed (ref %s): %s', $ref, $e), ['exception' => $e]);
        return $ref;
    }
}
