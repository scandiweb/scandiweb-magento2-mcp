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
use Scandiweb\Mcp\Model\Change\PreparingTargetInterface;
use Scandiweb\Mcp\Model\Change\RevertibleActionTargetInterface;
use Scandiweb\Mcp\Model\Seo\UrlRewrites;

/**
 * Creates or deletes a custom URL rewrite (redirect). Revert deletes what was created while it is unchanged, or
 * creates the deleted one again (under a new id).
 */
class UrlRewriteActionTarget implements PreparingTargetInterface, RevertibleActionTargetInterface
{
    public const TYPE = 'url_rewrite_action';

    public function __construct(private readonly UrlRewrites $rewrites)
    {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return UrlRewrites::ACL;
    }

    public function getFields(): array
    {
        return ['action' => 'text', 'params' => 'text', 'what_happens' => 'text'];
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
        return [UrlRewrites::ACL];
    }

    public function isRevertible(array $payload): bool
    {
        return true;
    }

    public function getRevertAclResourcesFor(array $payload): array
    {
        return [UrlRewrites::ACL];
    }

    public function prepare(array $in): array
    {
        if (($in['action'] ?? '') === 'delete') {
            $row = $this->rewrites->custom((int)($in['id'] ?? 0));
            return [
                'ref' => (string)$row['id'],
                'label' => sprintf('Delete URL rewrite #%d /%s', $row['id'], $row['request_path']),
                'payload' => [
                    'action' => 'delete',
                    'params' => ['row' => $row],
                    'what_happens' => [sprintf('Deletes the %s from /%s to %s in store view %d. That URL then shows whatever Magento finds there (often a 404 page).',
                        $row['redirect_type'] ? $row['redirect_type'] . ' redirect' : 'rewrite', $row['request_path'], $row['target_path'], $row['store_id'])],
                    'warnings' => [],
                    'undo' => 'creates the same rewrite again (with a new id)',
                ],
                'warnings' => [],
            ];
        }
        $storeId = $this->rewrites->storeId($in['store'] ?? '');
        $request = $this->rewrites->cleanPath((string)($in['request_path'] ?? ''), 'request_path');
        $target = $this->rewrites->cleanPath((string)($in['target_path'] ?? ''), 'target_path');
        $type = (int)($in['redirect_type'] ?? 301);
        if (!isset(UrlRewrites::REDIRECT_TYPES[$type])) {
            throw new LocalizedException(__('redirect_type must be 301, 302 or 0 (no redirect).'));
        }
        if ($request === $target) {
            throw new LocalizedException(__('request_path and target_path are the same; that would redirect to itself.'));
        }
        $this->rewrites->assertFree($request, $storeId);
        $params = ['request_path' => $request, 'target_path' => $target, 'redirect_type' => $type, 'store_id' => $storeId,
            'description' => isset($in['description']) && $in['description'] !== '' ? mb_substr((string)$in['description'], 0, 255) : null];
        $warnings = [];
        if (preg_match('#^https?://#i', $target)) {
            $warnings[] = 'The target is another website: visitors of /' . $request . ' leave this store.';
        }
        return [
            'ref' => $storeId . ':' . $request,
            'label' => sprintf('Redirect /%s → %s', mb_substr($request, 0, 100), mb_substr($target, 0, 100)),
            'payload' => [
                'action' => 'create',
                'params' => $params,
                'what_happens' => [sprintf('Creates a %s from /%s to %s in store view %d.', UrlRewrites::REDIRECT_TYPES[$type], $request, $target, $storeId),
                    'Full page cache may still serve the old answer for that URL until the cache is refreshed.'],
                'warnings' => $warnings,
                'undo' => 'deletes the rewrite again while it is unchanged',
            ],
            'warnings' => $warnings,
        ];
    }

    public function execute(array $payload): mixed
    {
        $p = (array)$payload['params'];
        if ($payload['action'] === 'delete') {
            $row = (array)$p['row'];
            $now = $this->rewrites->custom((int)$row['id']);
            if ($now != $row) {
                throw new LocalizedException(__('URL rewrite #%1 was changed after the delete was proposed; nothing was deleted.', $row['id']));
            }
            $this->rewrites->delete((int)$row['id']);
            return ['deleted' => (int)$row['id']];
        }
        $this->rewrites->assertFree((string)$p['request_path'], (int)$p['store_id']);
        $id = $this->rewrites->insert($p);
        return ['url_rewrite_id' => $id, 'snapshot' => $this->rewrites->get($id)];
    }

    public function revertAction(array $payload, mixed $result = null): mixed
    {
        if ($payload['action'] === 'delete') {
            $row = (array)$payload['params']['row'];
            $this->rewrites->assertFree((string)$row['request_path'], (int)$row['store_id']);
            $id = $this->rewrites->insert($row);
            return ['note' => sprintf('URL rewrite created again as #%d.', $id)];
        }
        $id = (int)($result['url_rewrite_id'] ?? 0);
        try {
            $now = $this->rewrites->get($id);
        } catch (LocalizedException) {
            return ['note' => sprintf('URL rewrite #%d was already deleted.', $id)];
        }
        if ($now != (array)($result['snapshot'] ?? [])) {
            throw new LocalizedException(__('URL rewrite #%1 was changed after it was created; it is kept.', $id));
        }
        $this->rewrites->delete($id);
        return ['note' => sprintf('URL rewrite #%d deleted.', $id)];
    }
}
