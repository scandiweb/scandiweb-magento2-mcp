<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Model\Change\Target;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\Api\RecordState;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;
use Scandiweb\Mcp\Model\Record\RecordCatalog;
use Scandiweb\Mcp\Model\Record\RecordPolicy;
use Scandiweb\Mcp\Model\Record\RecordStore;

/**
 * Creates, updates or deletes one record of a module that has no API. Everything is checked again at approval.
 * "params" holds per field the value of now and the new one.
 */
class RecordTarget implements RevertibleActionTargetInterface
{
    public function __construct(
        private readonly RecordCatalog $catalog,
        private readonly RecordPolicy $policy,
        private readonly RecordStore $store
    ) {
    }

    public function getType(): string
    {
        return 'record';
    }

    public function requiredPermission(): string
    {
        return 'Scandiweb_Mcp::use';
    }

    public function getFields(): array
    {
        return ['record' => 'text', 'action' => 'text', 'id' => 'text', 'params' => 'text', 'what_happens' => 'text', 'warnings' => 'text', 'undo' => 'text', 'can_revert' => 'bool'];
    }

    public function load(string $ref, ?int $storeId): array
    {
        return ['label' => $ref, 'values' => []];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->execute($values);
    }

    public function requiredPermissionsFor(array $payload): array
    {
        return ['Magento_Backend::all'];
    }

    public function execute(array $payload): mixed
    {
        $type = $this->type($payload);
        $id = (string)($payload['id'] ?? '');
        $new = self::side($payload, 'new');
        if ($payload['action'] === 'create') {
            ['id' => $id, 'overwrote' => $overwrote] = $this->store->create($type, $new);
            if ($overwrote) {
                return ['id' => $id, 'overwrote' => true, 'note' => 'A matching record existed and the extension saved over it instead of adding a new one. Tell the user. Revert is not possible.'];
            }
            if ($id === '') {
                return ['id' => '', 'note' => 'Created; the module does not tell the new id, so Revert is not possible.'];
            }
            $record = $this->store->read($type, $id);
            $kept = array_filter($record, static fn(string $f): bool => !RecordPolicy::isSecret($f) && !self::isTimestamp($f), ARRAY_FILTER_USE_KEY);
            // The whole record: Revert deletes it only while nobody changed anything in it.
            return ['id' => $id, 'saved' => $kept] + $this->outcome($new, $record);
        }
        $now = $this->store->read($type, $id);
        $this->assertSame(self::side($payload, 'now'), $now, 'since it was proposed', 'Nothing was applied; propose the change again.');
        if ($payload['action'] === 'delete') {
            $this->store->delete($type, $id);
            if ($this->exists($type, $id)) {
                throw new LocalizedException(__('The module did not delete the record.'));
            }
            return ['deleted' => $id];
        }
        $this->store->update($type, $id, $new);
        $after = $this->store->read($type, $id);
        $side = [];
        foreach ($now as $field => $value) {
            if (!array_key_exists($field, $new) && !RecordState::same($value, $after[$field] ?? null) && !self::isTimestamp($field) && !RecordPolicy::isSecret($field)) {
                $side[$field] = $value;
            }
        }
        return $this->outcome($new, $after) + ($side ? [
            'also_changed' => $side,
            'also_changed_note' => 'The module changed these fields too, although they were not sent; their old values are listed. Tell the user.',
        ] : []);
    }

    public function isRevertible(array $payload): bool
    {
        return !empty($payload['can_revert']);
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return $this->requiredPermissionsFor($payload);
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        $type = $this->type($payload);
        $id = (string)($payload['action'] === 'create' ? ($result['id'] ?? '') : $payload['id']);
        if (!empty($result['overwrote'])) {
            throw new LocalizedException(__('The extension saved over an existing record, so deleting it would not bring the old one back. Fix it by hand.'));
        }
        if ($id === '') {
            throw new LocalizedException(__('The id of the new record is not known, so it cannot be removed automatically.'));
        }
        $this->assertSame((array)($result['saved'] ?? []), $this->store->read($type, $id), 'after it was applied', 'Nothing was reverted.');
        if ($payload['action'] === 'create') {
            $this->store->delete($type, $id);
            return [];
        }
        $old = self::side($payload, 'now');
        $this->store->update($type, $id, $old);
        $after = $this->store->read($type, $id);
        $left = array_keys(array_filter($old, static fn($v, $f): bool => !RecordState::same($v, $after[$f] ?? null), ARRAY_FILTER_USE_BOTH));
        return $left ? ['note' => sprintf('The module did not put these back exactly, check them: %s.', implode(', ', $left))] : [];
    }

    /** What was really stored for the fields that were sent. */
    private function outcome(array $new, array $after): array
    {
        $saved = array_intersect_key($after, $new);
        $different = array_keys(array_filter($new, static fn($v, $f): bool => !RecordState::same($v, $after[$f] ?? null)
            && !(is_string($v) && ($after[$f] ?? null) === $v . ' 00:00:00'), ARRAY_FILTER_USE_BOTH));
        return ['saved' => $saved] + ($different ? ['not_stored_as_sent' => $different, 'note' => 'The module stored other values than were sent in these fields. Tell the user.'] : []);
    }

    private function exists(array $type, string $id): bool
    {
        try {
            $this->store->load($type, $id);
            return true;
        } catch (LocalizedException) {
            return false;
        }
    }

    private function assertSame(array $expected, array $now, string $when, string $then): void
    {
        $changed = array_keys(array_filter($expected, static fn($v, $f): bool => !self::isTimestamp((string)$f) && !RecordState::same($v, $now[$f] ?? null), ARRAY_FILTER_USE_BOTH));
        if ($changed) {
            throw new LocalizedException(__('Changed by someone else %1: %2. %3', $when, implode(', ', $changed), $then));
        }
    }

    /** Set by the save itself, so a new value says nothing. */
    private static function isTimestamp(string $field): bool
    {
        return (bool)preg_match('/(updated|modified)/', $field);
    }

    private static function side(array $payload, string $side): array
    {
        $values = [];
        foreach ((array)($payload['params'] ?? []) as $field => $pair) {
            if (is_array($pair) && array_key_exists($side, $pair)) {
                $values[$field] = $pair[$side];
            }
        }
        return $values;
    }

    private function type(array $payload): array
    {
        $type = $this->catalog->get((string)($payload['record'] ?? ''))
            ?? throw new LocalizedException(__('This store has no records "%1".', $payload['record'] ?? ''));
        if ($reason = $this->policy->writeDenial($type)) {
            throw new LocalizedException(__($reason));
        }
        return $type;
    }
}
