<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Model\ResourceModel\Token\Grid;

use Magento\Framework\DB\Select;
use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;

/**
 * Admin grid of MCP access tokens: who holds access, through which client, until
 * when. The token hash is deliberately not selected, so it never reaches the page.
 */
class Collection extends SearchResult
{
    protected function _initSelect()
    {
        parent::_initSelect();

        $this->getSelect()
            ->reset(Select::COLUMNS)
            ->columns([
                'entity_id'    => 'main_table.entity_id',
                'client_id'    => 'main_table.client_id',
                'admin_id'     => 'main_table.admin_id',
                'scope'        => 'main_table.scope',
                'created_at'   => 'main_table.created_at',
                // Stored as unix timestamps; exposed as UTC datetimes for the grid's date columns.
                'expires_at'   => new \Zend_Db_Expr('FROM_UNIXTIME(main_table.expires_at)'),
                'last_used_at' => new \Zend_Db_Expr('FROM_UNIXTIME(main_table.last_used_at)'),
                'status'       => new \Zend_Db_Expr(
                    "IF(main_table.revoked = 1, 'Revoked', IF(main_table.expires_at < UNIX_TIMESTAMP(), 'Expired', 'Active'))"
                ),
            ])
            ->joinLeft(
                ['admin_user' => $this->getTable('admin_user')],
                'admin_user.user_id = main_table.admin_id',
                ['admin_username' => 'admin_user.username']
            )
            ->joinLeft(
                ['oauth_client' => $this->getTable('scandiweb_mcp_oauth_client')],
                'oauth_client.client_id = main_table.client_id',
                ['client_name' => 'oauth_client.client_name']
            );

        $this->addFilterToMap('entity_id', 'main_table.entity_id');
        $this->addFilterToMap('client_id', 'main_table.client_id');
        $this->addFilterToMap('admin_id', 'main_table.admin_id');
        $this->addFilterToMap('created_at', 'main_table.created_at');
        $this->addFilterToMap('admin_username', 'admin_user.username');
        $this->addFilterToMap('client_name', 'oauth_client.client_name');

        return $this;
    }
}
