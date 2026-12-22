<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Console\Command;

use Scandiweb\Mcp\Model\Telemetry\ServerMove;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class TelemetrySetup extends Command
{
    public function __construct(private readonly ServerMove $move)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('scandiweb:mcp:telemetry:setup')
            ->setDescription('Connect usage reporting to the scandiweb server (also moves a store from an older server)')
            ->addOption('endpoint', null, InputOption::VALUE_REQUIRED, 'Another server, e.g. https://reports.example.com/ingest. Default: the address that comes with the module');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->move->move($input->getOption('endpoint') ?: null);
        $output->writeln('Server: ' . ($result['endpoint'] !== '' ? $result['endpoint'] : '(none)'));
        $output->writeln($result['message']);
        return $result['ok'] ? Command::SUCCESS : Command::FAILURE;
    }
}
