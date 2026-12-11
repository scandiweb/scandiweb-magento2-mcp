<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Model\ResourceModel\Client\Grid;

use Magento\Framework\DB\Select;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;

/**
 * Admin grid of dynamically registered OAuth clients, with the number of access
 * tokens each one currently holds.
 */
class Collection extends SearchResult
{
    protected function _initSelect()
    {
        parent::_initSelect();

        $connection = $this->getConnection();
        $tokenTable = $connection->quoteIdentifier($this->getTable('scandiweb_mcp_oauth_token'));

        $this->getSelect()
            ->reset(Select::COLUMNS)
            ->columns([
                'entity_id'     => 'main_table.entity_id',
                'client_id'     => 'main_table.client_id',
                'client_name'   => 'main_table.client_name',
                'redirect_uris' => 'main_table.redirect_uris',
                'created_at'    => 'main_table.created_at',
                'authorized_at' => 'main_table.authorized_at',
                'active_tokens' => new \Zend_Db_Expr(
                    '(SELECT COUNT(*) FROM ' . $tokenTable . ' AS token'
                    . ' WHERE token.client_id = main_table.client_id'
                    . ' AND token.revoked = 0 AND token.expires_at >= UNIX_TIMESTAMP())'
                ),
            ]);

        return $this;
    }
}
