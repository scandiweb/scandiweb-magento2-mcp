<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Console\Command;

use Magento\Framework\Exception\LocalizedException;
use Scandiweb\Mcp\Model\OAuth\ClientBook;
use Scandiweb\Mcp\Model\OAuth\Urls;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ClientCreate extends Command
{
    public function __construct(
        private readonly ClientBook $clients,
        private readonly Urls $urls
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('scandiweb:mcp:client:create')
            ->setDescription('Register an AI client (Claude, ChatGPT, ...) that may connect to this store')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Shown on the consent screen, e.g. "Claude"')
            ->addOption('redirect-uri', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exact OAuth redirect URI (repeatable)')
            ->addOption('scope', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'mcp:read and/or mcp:write', ['mcp:read'])
            ->addOption('client-id', null, InputOption::VALUE_REQUIRED, 'Use a fixed client_id instead of a random one');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $clientId = $this->clients->create(
                (string)$input->getOption('name'),
                (array)$input->getOption('redirect-uri'),
                (array)$input->getOption('scope'),
                null,
                $input->getOption('client-id') ?: null
            );
        } catch (LocalizedException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $output->writeln('client_id:  ' . $clientId);
        $output->writeln('MCP URL:    ' . $this->urls->getResource());
        $output->writeln('No client secret: this is a public client, protected by PKCE and the admin consent screen.');
        return Command::SUCCESS;
    }
}
