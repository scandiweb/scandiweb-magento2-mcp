<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Scandiweb\Mcp\Model\Compat\ModuleVersion;
use Scandiweb\Mcp\Model\Config;
use Scandiweb\Mcp\Model\Connect\Presets;
use Scandiweb\Mcp\Model\OAuth\ClientBook;
use Scandiweb\Mcp\Model\OAuth\Urls;

class Connect extends Template
{
    protected $_template = 'Scandiweb_Mcp::connect.phtml';

    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly Urls $urls,
        private readonly ClientBook $clients,
        private readonly ModuleVersion $version,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function version(): string
    {
        return $this->version->installed();
    }

    public function mcpUrl(): string
    {
        return $this->urls->getResource();
    }

    public function claudeInstallUrl(bool $forOrganisation = false): string
    {
        return Presets::claudeInstallUrl($this->mcpUrl(), 'Magento ' . $this->host(), $forOrganisation);
    }

    public function vscodeInstallUrl(): string
    {
        return Presets::vscodeInstallUrl($this->mcpUrl(), $this->host());
    }

    private function host(): string
    {
        return (string)parse_url($this->mcpUrl(), PHP_URL_HOST);
    }

    public function claudeCodeCommand(): string
    {
        return Presets::claudeCodeCommand($this->mcpUrl(), (string)parse_url($this->mcpUrl(), PHP_URL_HOST));
    }

    /** @return array<string, array{ok: bool, text: string, fix?: string}> */
    public function checks(): array
    {
        $https = str_starts_with($this->mcpUrl(), 'https://');
        return [
            'on' => $this->config->isServerEnabled()
                ? ['ok' => true, 'text' => (string)__('The connector accepts AI connections.')]
                : ['ok' => false, 'text' => (string)__('The connector is switched off.'), 'fix' => 'enable'],
            'role' => ['ok' => true, 'text' => (string)__('Your admin role may use the connector. The AI can only do what this role can do in Magento.')],
            'https' => $https
                ? ['ok' => true, 'text' => (string)__('The store is on https, so AI apps on the internet can reach it.')]
                : ['ok' => false, 'text' => (string)__('The store is not on https. Claude and ChatGPT connect only to a public https address.')],
            'bridge' => $this->config->isApiBridgeEnabled() && $this->config->getApiBridgeAllowedRoutes()
                ? ['ok' => true, 'text' => (string)__('The REST bridge is on: the AI can use any Magento API route and read any admin grid your role allows.')]
                : ['ok' => false, 'text' => (string)__('The REST bridge is off: the AI can use only its built-in tools.'), 'fix' => 'bridge'],
            'images' => ($hosts = $this->config->getImageHosts())
                ? ['ok' => true, 'text' => (string)__('The AI may add product and category images from: %1.', implode(', ', $hosts))]
                : ['ok' => false, 'text' => (string)__('Images from URLs are off: no image hosts are allowed yet.'), 'fix' => 'images'],
            'privacy' => $this->config->isCustomerDataHidden()
                ? ['ok' => true, 'text' => (string)__('Customer data stays in your store: the AI gets no names, emails, phone numbers, addresses or order comments, for any admin role.')]
                : ['ok' => true, 'text' => (string)__('Customer data follows the admin role: roles with "See unmasked customer data through AI" send real customer details to the AI.')],
            'write' => $this->config->isWritingAllowed()
                ? ['ok' => true, 'text' => (string)__('The AI may propose changes; each one waits for approval in AI proposed changes.')]
                : ['ok' => true, 'text' => (string)__('Read-only: the AI cannot propose changes (Settings → Let the AI propose store changes).')],
        ];
    }

    public function cimd(): bool
    {
        return $this->config->isCimdEnabled();
    }

    public function dcr(): bool
    {
        return $this->config->isDcrEnabled();
    }

    public function hasClient(string $id): bool
    {
        return $this->clients->get($id) !== null;
    }

    public function can(string $resource): bool
    {
        return $this->_authorization->isAllowed($resource);
    }

    public function postUrl(): string
    {
        return $this->getUrl('scandiweb_mcp/connect/post');
    }
}
