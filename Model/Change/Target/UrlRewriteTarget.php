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
use Scandiweb\Mcp\Model\Change\CheckingTargetInterface;
use Scandiweb\Mcp\Model\Change\ValidatingTargetInterface;
use Scandiweb\Mcp\Model\Seo\UrlRewrites;

/**
 * One custom URL rewrite (redirect) by id: request path, target path, redirect type, description.
 */
class UrlRewriteTarget implements ValidatingTargetInterface, CheckingTargetInterface
{
    public const TYPE = 'url_rewrite';
    private const FIELDS = ['request_path' => 'string', 'target_path' => 'string', 'redirect_type' => 'option', 'description' => 'text'];

    private int $loadedId = 0;
    private int $loadedStore = 0;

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
        return self::FIELDS;
    }

    public function load(string $ref, ?int $storeId): array
    {
        $row = $this->rewrites->custom((int)$ref);
        $this->loadedId = $row['id'];
        $this->loadedStore = $row['store_id'];
        return [
            'label' => sprintf('URL rewrite #%d /%s (store view %d)', $row['id'], $row['request_path'], $row['store_id']),
            'values' => [
                'request_path' => $row['request_path'],
                'target_path' => $row['target_path'],
                'redirect_type' => (string)$row['redirect_type'],
                'description' => $row['description'],
            ],
        ];
    }

    public function validateValue(string $field, mixed $value): mixed
    {
        return match ($field) {
            'request_path', 'target_path' => $this->rewrites->cleanPath((string)$value, $field),
            'redirect_type' => isset(UrlRewrites::REDIRECT_TYPES[(int)$value]) ? (string)(int)$value
                : throw new LocalizedException(__('redirect_type must be 301, 302 or 0 (no redirect).')),
            default => $value,
        };
    }

    public function check(array $resulting, array $changed): array
    {
        if (isset($changed['request_path']) && $this->loadedId) {
            $this->rewrites->assertFree((string)$changed['request_path'], $this->loadedStore, $this->loadedId);
        }
        if ($resulting['request_path'] === $resulting['target_path']) {
            throw new LocalizedException(__('request_path and target_path are the same; that would redirect to itself.'));
        }
        return [];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        $this->rewrites->custom((int)$ref);
        if (isset($values['redirect_type'])) {
            $values['redirect_type'] = (int)$values['redirect_type'];
        }
        $this->rewrites->update((int)$ref, $values);
    }
}
