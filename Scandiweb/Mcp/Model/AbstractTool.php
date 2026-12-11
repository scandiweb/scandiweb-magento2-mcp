<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @author    Vitalijs Visnakovs <info@scandiweb.com>
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */

declare(strict_types=1);

namespace Scandiweb\Mcp\Model;

use Magento\Framework\Acl;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Psr\Log\LoggerInterface;
use Scandiweb\Mcp\Api\AuthContextInterface;
use Scandiweb\Mcp\Api\ToolInterface;

/**
 * Base class for MCP tools. Provides:
 *  - the authenticated admin context (setAuthContext),
 *  - native Magento ACL checks (requireAnyResource / isAllowed),
 *  - a secure-area write wrapper (runSecure),
 *  - {success,data} / {error:{message}} envelopes, including one for caught
 *    exceptions that keeps internal detail out of the response (exceptionError),
 *  - automatic tool naming (vendor_module_tool) and a readable title.
 */
abstract class AbstractTool implements ToolInterface
{
    /** Messages that look like SQL, stack frames or file paths are never shown to the client. */
    private const UNSAFE_MESSAGE = '~SQLSTATE|\\b(SELECT|INSERT|UPDATE|DELETE)\\b.+\\b(FROM|INTO|SET)\\b|\\.php\\b'
        . '|(?<![\\w:/.])/[\\w.-]+/[\\w.-]+|\\b[A-Za-z]:\\\\|Stack trace~is';

    protected ?AuthContextInterface $authContext = null;

    private ?Acl $acl = null;

    public function __construct(
        protected AclBuilder $aclBuilder,
        protected Registry $registry,
        protected ModuleManager $moduleManager,
        protected ObjectManagerInterface $objectManager
    ) {
    }

    /**
     * Called by the MCP server before execute() (detected via method_exists).
     */
    public function setAuthContext(AuthContextInterface $authContext): void
    {
        $this->authContext = $authContext;
    }

    // --- identity ----------------------------------------------------------

    public function getName(): string
    {
        $class = $this->originalClass();
        $parts = explode('\\', $class);
        $short = (new \ReflectionClass($class))->getShortName();
        $tool  = strtolower((string)preg_replace('/Tool$/', '', $short));

        return strtolower($parts[0]) . '_' . strtolower($parts[1]) . '_' . $tool;
    }

    public function getTitle(): string
    {
        $short = (new \ReflectionClass($this->originalClass()))->getShortName();
        $name  = preg_replace('/Tool$/', '', $short);

        return ucwords(trim((string)preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', (string)$name)));
    }

    abstract public function getDescription(): string;

    abstract public function getInputSchema(): array;

    abstract public function execute(array $arguments): array;

    // --- ACL ---------------------------------------------------------------

    private function getAcl(): Acl
    {
        if ($this->acl === null) {
            $this->acl = $this->aclBuilder->getAcl();
        }

        return $this->acl;
    }

    protected function isAllowed(string $resource): bool
    {
        $roleId = $this->authContext?->getAdminRoleId();
        if ($roleId === null) {
            return false;
        }
        try {
            return $this->getAcl()->isAllowed($roleId, $resource);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * @return array<string,mixed>|null Access-denied envelope, or null if allowed.
     */
    protected function requireAnyResource(string ...$resources): ?array
    {
        if ($this->authContext === null || $this->authContext->getAdminRoleId() === null) {
            return $this->error('Authentication required.');
        }
        foreach ($resources as $resource) {
            if ($this->isAllowed($resource)) {
                return null;
            }
        }

        return ['success' => false, 'error' => ['message' => 'Access denied.'], 'required_resources' => array_values($resources)];
    }

    // --- execution helpers -------------------------------------------------

    /**
     * Run a write/delete under the isSecureArea flag, restoring it afterwards.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    protected function runSecure(callable $fn)
    {
        $previous = $this->registry->registry('isSecureArea');
        if ($previous === null) {
            $this->registry->register('isSecureArea', true, true);
        }
        try {
            return $fn();
        } finally {
            if ($previous === null) {
                $this->registry->unregister('isSecureArea');
            }
        }
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    protected function success(array $data): array
    {
        return ['success' => true, 'data' => $data];
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    protected function error(string $message, array $extra = []): array
    {
        return array_merge(['success' => false, 'error' => ['message' => $message]], $extra);
    }

    /**
     * Error envelope for a caught exception.
     *
     * Magento's own user-facing exceptions (validation, "no such entity", …) are
     * passed on, because the connected AI needs them to correct its call. Anything
     * else — or a message that looks like SQL or a file path — is written to the
     * log and replaced with a reference, so internals are not disclosed.
     *
     * @return array<string,mixed>
     */
    protected function exceptionError(string $context, \Throwable $e): array
    {
        $message = $this->safeExceptionMessage($e);
        if ($message !== null) {
            return $this->error($context . ': ' . $message);
        }

        $reference = bin2hex(random_bytes(4));
        try {
            $this->errorLogger()->error(
                sprintf('tool %s: %s [ref %s]: %s', $this->getName(), $context, $reference, $e->getMessage()),
                ['exception' => $e]
            );
        } catch (\Throwable $loggingFailure) {
            // Logging must never turn a handled failure into a fatal one.
        }

        return $this->error(sprintf('%s. Details are in the server log (ref %s).', $context, $reference));
    }

    /**
     * The module's own log (var/log/scandiweb_mcp.log), falling back to Magento's.
     */
    private function errorLogger(): LoggerInterface
    {
        try {
            $logger = $this->objectManager->get('Scandiweb\\Mcp\\Logger\\Logger');
            if ($logger instanceof LoggerInterface) {
                return $logger;
            }
        } catch (\Throwable $e) {
            // fall through to the default logger
        }

        return $this->objectManager->get(LoggerInterface::class);
    }

    /**
     * The exception's message when it is safe to show to the client, else null.
     */
    protected function safeExceptionMessage(\Throwable $e): ?string
    {
        // Filesystem errors are localized too, but they quote server paths.
        if (!$e instanceof LocalizedException || $e instanceof FileSystemException) {
            return null;
        }
        $message = $e->getMessage();

        return $message === '' || preg_match(self::UNSAFE_MESSAGE, $message) ? null : $message;
    }

    /**
     * Walk past Magento interceptor wrappers to the concrete tool class so naming
     * is stable on compiled (di:compile) environments.
     */
    private function originalClass(): string
    {
        $class = static::class;
        while (str_ends_with($class, '\\Interceptor')) {
            $parent = (new \ReflectionClass($class))->getParentClass();
            if (!$parent) {
                break;
            }
            $class = $parent->getName();
        }

        return $class;
    }
}
