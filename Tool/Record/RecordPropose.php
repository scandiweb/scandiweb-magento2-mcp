<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);
namespace Scandiweb\Mcp\Tool\Record;

use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Api\Data\ToolOutcome;
use Scandiweb\Mcp\Api\OptionalToolInterface;
use Scandiweb\Mcp\Model\Api\RecordState;
use Scandiweb\Mcp\Model\Api\RoutePolicy;
use Scandiweb\Mcp\Model\Audit\SensitiveDataScrubber;
use Scandiweb\Mcp\Model\Change\ChangeService;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Privacy\UnknownFields;
use Scandiweb\Mcp\Model\Record\RecordCatalog;
use Scandiweb\Mcp\Model\Record\RecordFields;
use Scandiweb\Mcp\Model\Record\RecordPolicy;
use Scandiweb\Mcp\Model\Record\RecordStore;
use Scandiweb\Mcp\Model\Token\McpTokenUserContext;
use Scandiweb\Mcp\Model\Tool\PiiMasker;

/**
 * Proposes creating, updating or deleting one record. Nothing runs until an admin approves it.
 */
class RecordPropose implements OptionalToolInterface
{
    public function __construct(
        private readonly RecordCatalog $catalog,
        private readonly RecordPolicy $policy,
        private readonly RecordFields $fields,
        private readonly RecordStore $store,
        private readonly ChangeService $changes,
        private readonly McpTokenUserContext $userContext,
        private readonly LoggerInterface $logger,
        private readonly Config $config,
        private readonly PiiMasker $piiMasker,
        private readonly SensitiveDataScrubber $scrubber
    ) {
    }

    public function toolName(): string
    {
        return 'record_propose';
    }

    public function toolTitle(): string
    {
        return 'Propose a change to a record of an extension without an API';
    }

    public function aiGuidance(): string
    {
        return 'Proposes to create, update or delete one record (see record_type_list; can_change must be true). Read the record first and send raw values '
            . 'in the same form as record_read shows them. Nothing runs until an admin approves it. An update and a create can be reverted, a delete cannot. '
            . 'The extension\'s admin form may check more than its save does, so propose only values like those of existing records.';
    }

    public function argumentsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'record' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Name from record_type_list'],
                'action' => ['type' => 'string', 'enum' => ['create', 'update', 'delete']],
                'id' => ['type' => 'string', 'maxLength' => 200, 'description' => 'For update and delete'],
                'values' => ['type' => 'object', 'description' => 'For create and update: field name => new value; only fields to set'],
                'summary' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 200, 'description' => 'What changes, in the user\'s words'],
                'reason' => ['type' => 'string', 'maxLength' => 2000],
            ],
            'required' => ['record', 'action', 'summary'],
            'additionalProperties' => false,
        ];
    }

    public function requiredPermission(): string
    {
        return 'Scandiweb_Mcp::use';
    }

    public function isOffered(): bool
    {
        return $this->config->isApiBridgeEnabled();
    }

    public function notOfferedReason(): string
    {
        return 'The REST bridge is switched off on this store; it also covers the records of extensions.';
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function invoke(array $arguments): ToolOutcome
    {
        $type = $this->catalog->get((string)$arguments['record']);
        if ($type === null) {
            return ToolOutcome::fail(sprintf('This store has no records "%s" without an API. Use record_type_list.', $arguments['record']));
        }
        if ($reason = $this->policy->writeDenial($type)) {
            return ToolOutcome::fail($reason);
        }
        $action = (string)$arguments['action'];
        $id = trim((string)($arguments['id'] ?? ''));
        $values = $action === 'delete' ? [] : (array)($arguments['values'] ?? []);
        if (($action === 'create') !== ($id === '')) {
            return ToolOutcome::fail($action === 'create' ? 'A new record gets its id from Magento; leave "id" out.' : 'Give the id of the record.');
        }
        if ($action !== 'delete' && !$values) {
            return ToolOutcome::fail('Give the fields to set in "values".');
        }
        if ($action === 'delete' && !$type['delete']) {
            return ToolOutcome::fail('The extension offers no way to delete these records.');
        }
        if ($reason = RoutePolicy::bodyDenialReason($values)) {
            return ToolOutcome::fail($reason);
        }
        foreach (array_keys($values) as $field) {
            if (RecordPolicy::isSecret((string)$field)) {
                return ToolOutcome::fail(sprintf('The field "%s" holds a secret and cannot be changed through the AI connector (security).', $field));
            }
        }
        try {
            $now = $action === 'create' ? [] : $this->store->read($type, $id);
            // Same setters as at approval, on an object that is never saved: wrong fields and types are found now.
            $trial = $action === 'create' ? $this->store->blank($type) : $this->store->load($type, $id);
            $idField = method_exists($trial, 'getIdFieldName') ? $trial->getIdFieldName() : null;
            if (array_intersect(array_keys($values), array_filter(['id', 'entity_id', $idField]))) {
                return ToolOutcome::fail('The id of a record cannot be set.');
            }
            $this->fields->set($trial, $type['entity'], $values);
        } catch (LocalizedException $e) {
            return ToolOutcome::fail($e->getMessage() . ' Nothing was proposed.');
        } catch (\Throwable $e) {
            $this->logger->error('MCP record_propose ' . $type['name'] . ': ' . $e->getMessage(), ['exception' => $e]);
            return ToolOutcome::fail('The extension\'s own code did not accept these values; the error is in the store log. Nothing was proposed.');
        }
        $payload = $this->payload($type, $action, $id, $values, $now);
        if (!$payload['params']) {
            return ToolOutcome::fail('Nothing would change: the record already has these values.');
        }
        $change = $this->changes->proposeAction(
            (array)$this->userContext->getIdentity(),
            $this->toolName(),
            'record',
            $type['name'] . ($id === '' ? '' : ' #' . $id),
            $arguments['summary'] . ' — ' . $action . ' ' . $type['name'] . ($id === '' ? '' : ' #' . $id),
            $payload,
            $arguments['reason'] ?? null
        );
        $how = $this->config->isChatApprovalEnabled()
            ? 'Show the user the summary and the values now and after. If the user explicitly confirms, call change_apply with this change_id; or approve via review_url in Magento admin.'
            : 'Show the user the summary, the values now and after, and the review_url. An admin must approve it in Magento admin.';
        return ToolOutcome::ok(['applied' => false, 'values' => $this->piiMasker->canSeePii() ? $payload['params'] : UnknownFields::hide($this->scrubber->scrub($payload['params']), true), 'what_happens' => $payload['what_happens'], 'warnings' => $payload['warnings'],
            'undo' => $payload['undo'], 'next_step' => $how] + $change);
    }

    private function payload(array $type, string $action, string $id, array $values, array $now): array
    {
        $params = [];
        if ($action === 'delete') {
            foreach ($now as $field => $value) {
                if (!RecordPolicy::isSecret($field)) {
                    $params[$field] = ['now' => $value];
                }
            }
        }
        $lost = [];
        $fields = $this->fields->describe($type['entity']);
        foreach ($values as $field => $value) {
            if ($action === 'create') {
                $params[$field] = ['new' => $value];
            } elseif (!RecordState::same($value, $now[$field] ?? null)) {
                $params[$field] = ['now' => $now[$field] ?? null, 'new' => $value];
                if (($now[$field] ?? null) === null && !$fields[$field]['nullable']) {
                    $lost[] = $field;
                }
            }
        }
        $canRevert = $action === 'create' ? $type['delete'] : ($action === 'update' && !$lost);
        return [
            'record' => $type['name'],
            'action' => $action,
            'id' => $id,
            'params' => $params,
            'what_happens' => [
                match ($action) {
                    'create' => sprintf('Creates a new record %s.', $type['name']),
                    'delete' => sprintf('Deletes the record %s #%s.', $type['name'], $id),
                    default => sprintf('Changes %s in the record %s #%s.', implode(', ', array_keys($params)), $type['name'], $id),
                },
                'Uses the extension\'s own save (' . $type['class'] . ') in All Store Views, as the approving admin.',
            ],
            'warnings' => ['The extension\'s admin form may check more than its save does. Compare the values with an existing record before approving.'],
            'undo' => match (true) {
                $canRevert && $action === 'create' => 'deletes the new record, if nobody changed it in the meantime',
                $canRevert => 'puts the old values back, if nobody changed them in the meantime',
                $lost !== [] => sprintf('No automatic undo: %s was empty and the extension cannot set it back to empty.', implode(', ', $lost)),
                default => 'No automatic undo.',
            },
            'can_revert' => $canRevert,
        ];
    }
}
