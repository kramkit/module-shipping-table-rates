<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Console;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Import\Csv;
use KramKit\ShippingTableRates\Model\Revision\Workspace;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Compare extends Command
{
    /**
     * @param Workspace $workspace
     * @param StoreManagerInterface $stores
     * @param Csv $csv
     */
    public function __construct(
        private readonly Workspace $workspace,
        private readonly StoreManagerInterface $stores,
        private readonly Csv $csv
    ) {
        parent::__construct('kramkit:shipping:compare');
    }

    /**
     * Define read-only release checks.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Compare a saved tariff with the active store view and check its scenario suite.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code or ID')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Saved revision ID')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'json or csv', 'json')
            ->addOption('fail-on-loss', null, InputOption::VALUE_NONE, 'Fail if any service disappears')
            ->addOption('fail-on-free', null, InputOption::VALUE_NONE, 'Fail on newly free services');
    }

    /**
     * Compare one immutable revision and report changes without writing any data.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $store = trim((string)$input->getOption('store'));
            $revision = (string)$input->getOption('revision');
            $format = $input->getOption('format');
            if ($store === '' || !preg_match('/^[1-9]\d{0,9}$/D', $revision)
                || !in_array($format, ['json', 'csv'], true)
            ) {
                throw new InvalidArgumentException('Supply --store and --revision. Choose json or csv.');
            }
            $storeId = (int)$this->stores->getStore($store)->getId();
            $report = $this->workspace->compare($storeId, (int)$revision);
            if ($format === 'json') {
                $json = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $output->writeln($json, OutputInterface::OUTPUT_RAW);
            } else {
                $this->export($report, $output);
            }
            $summary = $report['summary'];
            return !$summary['scenarios'] || $summary['failures']
                || ($input->getOption('fail-on-loss') && $summary['lost'])
                || ($input->getOption('fail-on-free') && $summary['new_free'])
                ? self::FAILURE : self::SUCCESS;
        } catch (InvalidArgumentException | LocalizedException $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }
    }

    /**
     * Keep one fixed column layout for results, counters and diagnostics.
     *
     * @param array $report
     * @param OutputInterface $output
     * @return void
     */
    private function export(array $report, OutputInterface $output): void
    {
        $output->writeln('type,scenario,method,before,after,status,before_row,row,reason');
        foreach ($report['changes'] as $change) {
            $output->write($this->csv->encode([
                'result', $change['scenario'], $change['method'], $change['before'], $change['after'],
                $change['status'], $change['before_row'], $change['row'], $change['reason'],
            ]), false, OutputInterface::OUTPUT_RAW);
        }
        foreach ($report['summary'] as $name => $value) {
            $output->write($this->csv->encode(['summary', '', '', '', $value, $name, '', '', '']));
        }
        foreach ($report['warnings'] as $warning) {
            $row = ['warning', '', '', '', '', '', '', '', $warning];
            $output->write($this->csv->encode($row), false, OutputInterface::OUTPUT_RAW);
        }
    }
}
