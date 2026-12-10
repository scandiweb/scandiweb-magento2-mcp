<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Ui\Component\Listing\Column;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * "Revoke" action for the access token grid (shown for active tokens only).
 */
class TokenActions extends Column
{
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private UrlInterface $urlBuilder,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    public function prepareDataSource(array $dataSource)
    {
        if (!isset($dataSource['data']['items'])) {
            return $dataSource;
        }

        foreach ($dataSource['data']['items'] as &$item) {
            if (!isset($item['entity_id']) || ($item['status'] ?? '') !== 'Active') {
                continue;
            }
            $item[$this->getData('name')] = [
                'revoke' => [
                    'href'    => $this->urlBuilder->getUrl('scandiweb_mcp/token/revoke', ['id' => $item['entity_id']]),
                    'label'   => __('Revoke'),
                    'confirm' => [
                        'title'   => __('Revoke access token'),
                        'message' => __('The client holding this token loses access to the MCP server immediately. Continue?'),
                    ],
                    'post'    => true,
                ],
            ];
        }

        return $dataSource;
    }
}
