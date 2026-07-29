<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Service;

use Magento\Integration\Api\UserTokenIssuerInterface;
use Magento\Integration\Model\CustomUserContext;
use Magento\Integration\Model\UserToken\UserTokenParametersFactory;

/**
 * Mints a Magento admin access token for a given admin user id — the same kind of
 * token Magento issues at /V1/integration/admin/token. This is what OAuth returns
 * as its access_token, so it validates through the same Bearer path (no separate
 * OAuth token store, and revocation/expiry are Magento-native).
 */
class AccessTokenIssuer
{
    public function __construct(
        private UserTokenIssuerInterface $tokenIssuer,
        private UserTokenParametersFactory $tokenParametersFactory
    ) {
    }

    public function issueForAdmin(int $adminId): string
    {
        $context = new CustomUserContext($adminId, CustomUserContext::USER_TYPE_ADMIN);

        return $this->tokenIssuer->create($context, $this->tokenParametersFactory->create());
    }
}
