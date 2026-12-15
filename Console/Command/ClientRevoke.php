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

class ClientRevoke extends Command
{
    public function __construct(private readonly ClientBook $clients)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('scandiweb:mcp:client:revoke')
            ->setDescription('Revoke an AI client and every token issued to it')
            ->addArgument('client_id', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->clients->revoke((string)$input->getArgument('client_id'))) {
            $output->writeln('<error>No such client.</error>');
            return Command::FAILURE;
        }
        $output->writeln('Revoked. Its tokens stop working immediately.');
        return Command::SUCCESS;
    }
}
