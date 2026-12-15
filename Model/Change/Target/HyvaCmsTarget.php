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
use Scandiweb\Mcp\Model\Change\ScopedAclTargetInterface;
use Scandiweb\Mcp\Model\Content\HyvaCms;

/**
 * The Hyvä CMS liveview companion of a CMS page or block ("page:12", "block:5"): draft and published JSON content and
 * the liveview switch. When liveview is on, the storefront shows the published JSON instead of the native CMS content.
 */
class HyvaCmsTarget implements ScopedAclTargetInterface
{
    public const TYPE = 'hyva_cms';
    private const FIELDS = ['draft_content' => 'html', 'published_content' => 'html', 'is_liveview_enabled' => 'bool'];

    public function __construct(private readonly HyvaCms $hyva)
    {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function requiredPermission(): string
    {
        return 'Magento_Backend::content';
    }

    public function requiredPermissionsForRef(string $ref): array
    {
        return [HyvaCms::acl($this->split($ref)[0])];
    }

    public function getFields(): array
    {
        return self::FIELDS;
    }

    public static function ref(string $type, int $cmsId): string
    {
        return $type . ':' . $cmsId;
    }

    public function load(string $ref, ?int $storeId): array
    {
        [$type, $id] = $this->split($ref);
        $companion = $this->hyva->companion($type, $id)
            ?? throw new LocalizedException(__('CMS %1 #%2 has no Hyvä liveview content; create it in the Hyvä CMS editor first.', $type, $id));
        return [
            'label' => sprintf('Hyvä liveview of CMS %s #%d', $type, $id),
            'values' => [
                'draft_content' => $companion->getDraftContent(),
                'published_content' => $companion->getPublishedContent(),
                'is_liveview_enabled' => (bool)$companion->isLiveviewEnabled(),
            ],
        ];
    }

    public function apply(string $ref, ?int $storeId, array $values): void
    {
        [$type, $id] = $this->split($ref);
        $companion = $this->hyva->companion($type, $id)
            ?? throw new LocalizedException(__('CMS %1 #%2 has no Hyvä liveview content any more.', $type, $id));
        foreach ($values as $field => $value) {
            match ($field) {
                'draft_content' => $companion->setDraftContent($value),
                'published_content' => $companion->setPublishedContent($value),
                'is_liveview_enabled' => $companion->setIsLiveviewEnabled((bool)$value),
            };
        }
        $this->hyva->save($type, $companion);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function split(string $ref): array
    {
        [$type, $id] = explode(':', $ref, 2) + [1 => '0'];
        if (!in_array($type, ['page', 'block'], true) || (int)$id < 1) {
            throw new LocalizedException(__('Invalid Hyvä CMS reference %1.', $ref));
        }
        return [$type, (int)$id];
    }
}
