<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Console\Command;

use Scandiweb\Mcp\Model\OAuth\ClientBook;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ClientScopes extends Command
{
    public function __construct(private readonly ClientBook $clients)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('scandiweb:mcp:client:scopes')
            ->setDescription('Set what an AI client may request: mcp:read and/or mcp:write')
            ->addArgument('client_id', InputArgument::REQUIRED)
            ->addArgument('scopes', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'e.g. mcp:read mcp:write');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $clientId = (string)$input->getArgument('client_id');
        if ($this->clients->get($clientId) === null || !$this->clients->setScopes($clientId, (array)$input->getArgument('scopes'))) {
            $output->writeln('<error>No such active client.</error>');
            return Command::FAILURE;
        }
        $output->writeln('Scopes now: ' . implode(' ', $this->clients->get($clientId)['allowed_scopes']));
        $output->writeln('Removed scopes stop working for existing connections at their next token refresh (within the access token lifetime); added scopes apply after the user connects again.');
        return Command::SUCCESS;
    }
}
