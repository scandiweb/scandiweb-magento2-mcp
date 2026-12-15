<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\StoreConfig;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class ScopeResolver
{
    public function __construct(private readonly StoreManagerInterface $storeManager)
    {
    }

    /**
     * @return array{scope: string, scope_id: int, scope_code: ?string}
     */
    public function resolve(string $scope, ?string $code): array
    {
        return match ($scope) {
            'default' => ['scope' => 'default', 'scope_id' => 0, 'scope_code' => null],
            'websites' => ['scope' => 'websites', 'scope_id' => (int)$this->storeManager->getWebsite($this->code($code))->getId(), 'scope_code' => $code],
            'stores' => ['scope' => 'stores', 'scope_id' => (int)$this->storeManager->getStore($this->code($code))->getId(), 'scope_code' => $code],
            default => throw new LocalizedException(__('Scope must be default, websites or stores.')),
        };
    }

    private function code(?string $code): string
    {
        if ($code === null || $code === '') {
            throw new LocalizedException(__('scope_code is required for website and store scope (see store_info).'));
        }
        return $code;
    }
}
