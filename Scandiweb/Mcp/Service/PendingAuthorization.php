<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Service;

use Magento\Backend\Model\Session;

/**
 * An authorization request that arrived before the admin was logged in.
 *
 * With admin secret keys on (Magento's default) a login always ends on the
 * startup page, so the consent screen the admin was heading for is lost and the
 * connecting application waits for an answer that never comes. The request is
 * kept in the admin session for a few minutes instead, and
 * {@see \Scandiweb\Mcp\Observer\ResumeAuthorization} sends the admin back to it.
 *
 * Only a request that already passed validation is kept, and the consent screen
 * validates it again on arrival.
 */
class PendingAuthorization
{
    private const KEY = 'scandiweb_mcp_pending_authorization';

    /** Long enough to log in and pass two-factor authentication. */
    private const LIFETIME_SECONDS = 600;

    /** Other modules may redirect too (2FA, forced password change): never loop. */
    private const MAX_RESUMES = 3;

    public function __construct(private Session $session)
    {
    }

    /**
     * @param array<string,string> $params validated authorization request parameters
     */
    public function remember(array $params): void
    {
        $this->session->setData(self::KEY, [
            'params'  => $params,
            'expires' => time() + self::LIFETIME_SECONDS,
            'resumes' => 0,
        ]);
    }

    public function exists(): bool
    {
        return is_array($this->session->getData(self::KEY));
    }

    /**
     * The parameters to return to the consent screen with, counting the attempt.
     * Null — and the request is dropped — once it expired or was tried too often.
     *
     * @return array<string,string>|null
     */
    public function resume(): ?array
    {
        $data = $this->session->getData(self::KEY);

        if (!is_array($data)
            || !is_array($data['params'] ?? null)
            || (int)($data['expires'] ?? 0) < time()
            || (int)($data['resumes'] ?? 0) >= self::MAX_RESUMES
        ) {
            $this->forget();

            return null;
        }

        $data['resumes'] = (int)$data['resumes'] + 1;
        $this->session->setData(self::KEY, $data);

        return $data['params'];
    }

    public function forget(): void
    {
        $this->session->unsetData(self::KEY);
    }
}
