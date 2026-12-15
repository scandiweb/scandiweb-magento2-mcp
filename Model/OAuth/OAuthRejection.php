<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Model\OAuth;

class OAuthRejection extends \RuntimeException
{
    /**
     * @param bool $redirectable false when client or redirect_uri cannot be trusted: show an error page, never redirect
     */
    public function __construct(
        private readonly string $error,
        string $description,
        private readonly bool $redirectable = false,
        private readonly int $httpStatus = 400
    ) {
        parent::__construct($description);
    }

    public function getError(): string
    {
        return $this->error;
    }

    public function isRedirectable(): bool
    {
        return $this->redirectable;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}
