<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_McpContent
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\McpContent\Tool;

use Scandiweb\Mcp\Model\AbstractTool;

/**
 * Shared foundation for the content-editing tools.
 *
 * Auth context injection, native-ACL gating (requireAnyResource / isAllowed), the
 * secure-area write wrapper (runSecure) and the {success}/{error} envelopes all
 * come from {@see AbstractTool}. This class only adds Hyvä-liveview awareness used
 * by the CMS tools.
 */
abstract class AbstractContentTool extends AbstractTool
{
    protected function isHyvaCmsAvailable(): bool
    {
        return $this->moduleManager->isEnabled('Hyva_CmsMagento');
    }

    /**
     * When a native CMS block/page has a Hyvä liveview companion that is enabled,
     * the storefront renders the Hyvä published content instead of the native
     * `content`. Native tools surface this so the model routes text edits to the
     * hyva_cms tool instead of silently editing invisible content.
     *
     * @param string $entityType 'block' | 'page'
     * @return array<string,mixed>|null
     */
    protected function getHyvaLiveviewStatus(string $entityType, int $entityId): ?array
    {
        if ($entityId <= 0 || !$this->isHyvaCmsAvailable()) {
            return null;
        }

        try {
            $repoClass = $entityType === 'page'
                ? \Hyva\CmsMagento\Api\PageRepositoryInterface::class
                : \Hyva\CmsMagento\Api\BlockRepositoryInterface::class;
            $repo = $this->objectManager->get($repoClass);

            $companion = $entityType === 'page'
                ? $repo->getByCmsPageId($entityId)
                : $repo->getByCmsBlockId($entityId);

            if ($companion === null) {
                return null;
            }

            $enabled = (bool)$companion->isLiveviewEnabled();

            return [
                'has_hyva_liveview' => true,
                'liveview_enabled'  => $enabled,
                'storefront_source' => $enabled ? 'hyva_published_content' : 'native_content',
                'note'              => $enabled
                    ? sprintf(
                        'Hyvä liveview is ENABLED for this %s: the storefront renders the Hyvä published content, '
                        . 'not the native "content" field. To change what visitors see, use the '
                        . 'scandiweb_mcpcontent_hyvacms tool.',
                        $entityType
                    )
                    : sprintf('A Hyvä liveview companion exists for this %s but is disabled; native content is rendered.', $entityType),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }
}
