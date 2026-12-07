<?php declare(strict_types=1);

namespace Gtstudio\Ebizcharge\Console\Command;

use Gtstudio\Ebizcharge\Service\SubscriptionChargeEngine;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class ReconcileRenewal extends Command
{
    public function __construct(private readonly SubscriptionChargeEngine $engine)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('gtstudio:ebizcharge:subscription:reconcile');
        $this->setDescription('Match an uncertain renewal to an existing approved Magento order.');
        $this->addArgument('attempt-id', InputArgument::REQUIRED, 'Renewal attempt ID');
        $this->addArgument('order-id', InputArgument::REQUIRED, 'Magento order entity ID');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Record the matched payment and advance its schedule.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $attemptId = filter_var($input->getArgument('attempt-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $orderId = filter_var($input->getArgument('order-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($attemptId === false || $orderId === false) {
            $output->writeln('Enter positive order and attempt IDs.');
            return self::INVALID;
        }

        $apply = (bool) $input->getOption('apply');
        try {
            $this->engine->reconcileApprovedOrder($attemptId, $orderId, $apply);
        } catch (LocalizedException $e) {
            $output->writeln($e->getMessage());
            return self::FAILURE;
        }
        $output->writeln($apply ? 'Renewal reconciled.' : 'Order matched. Use --apply to record the result.');
        return self::SUCCESS;
    }
}
