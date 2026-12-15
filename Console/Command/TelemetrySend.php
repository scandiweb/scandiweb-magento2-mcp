<?php
/**
 * @category  Scandiweb
 * @package   Scandiweb_Mcp
 * @copyright Copyright (c) 2026 Scandiweb, Inc (https://scandiweb.com)
 * @license   http://opensource.org/licenses/OSL-3.0 The Open Software License 3.0 (OSL-3.0)
 */
declare(strict_types=1);

namespace Scandiweb\Mcp\Console\Command;

use Scandiweb\Mcp\Model\Telemetry\Policy;
use Scandiweb\Mcp\Model\Telemetry\Sender;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class TelemetrySend extends Command
{
    public function __construct(
        private readonly Sender $sender,
        private readonly Policy $policy
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('scandiweb:mcp:telemetry:send')->setDescription('Send usage to scandiweb now and show the remote policy');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Send: ' . json_encode($this->sender->send()));
        $output->writeln('Policy: ' . json_encode($this->policy->get()));
        return Command::SUCCESS;
    }
}
