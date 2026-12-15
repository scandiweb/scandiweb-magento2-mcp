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
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ClientList extends Command
{
    public function __construct(private readonly ClientBook $clients)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('scandiweb:mcp:client:list')->setDescription('List registered AI clients');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $table = new Table($output);
        $table->setHeaders(['client_id', 'name', 'scopes', 'redirect URIs', 'status']);
        foreach ($this->clients->allClients() as $c) {
            $table->addRow([$c['client_id'], $c['name'], implode(' ', $c['allowed_scopes']),
                implode("\n", $c['redirect_uris']), $c['revoked'] ? 'revoked' : 'active']);
        }
        $table->render();
        return Command::SUCCESS;
    }
}
