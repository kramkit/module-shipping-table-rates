<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Console;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Import\Csv;
use KramKit\ShippingTableRates\Model\Import\Rejected;
use KramKit\ShippingTableRates\Model\Revision\RateBook;
use KramKit\ShippingTableRates\Model\Revision\Workspace;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Import extends Command
{
    /**
     * @param Workspace $workspace
     * @param RateBook $rates
     * @param StoreManagerInterface $stores
     * @param File $files
     */
    public function __construct(
        private readonly Workspace $workspace,
        private readonly RateBook $rates,
        private readonly StoreManagerInterface $stores,
        private readonly File $files
    ) {
        parent::__construct('kramkit:shipping:import');
    }

    /**
     * Provide a local, draft-only import path independent of web upload limits.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Check the current generation or save a shipping rate draft from local CSV files.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view code or ID')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Read current generation without importing')
            ->addOption('generation', null, InputOption::VALUE_REQUIRED, 'Expected active generation')
            ->addOption('label', null, InputOption::VALUE_REQUIRED, 'Draft label')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Rate CSV file')
            ->addOption('zones', null, InputOption::VALUE_REQUIRED, 'Zone CSV file')
            ->addOption('scenarios', null, InputOption::VALUE_REQUIRED, 'Scenario CSV file')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'kramkit, weight, price or qty', 'kramkit')
            ->addOption('method', null, InputOption::VALUE_REQUIRED, 'Native import service code', 'standard')
            ->addOption('title', null, InputOption::VALUE_REQUIRED, 'Native import service name', 'Standard');
    }

    /**
     * Save the complete source and index or return structured rejections.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $store = trim((string)$input->getOption('store'));
            if ($store === '') {
                throw new InvalidArgumentException('Supply --store.');
            }
            $id = (int)$this->stores->getStore($store)->getId();
            $this->workspace->checkStore($id);
            if ($input->getOption('status')) {
                $data = $this->rates->state($id);
            } else {
                $data = ['revision_id' => $this->save($input, $id), 'status' => 'draft'];
            }
            $json = json_encode(['store_id' => $id] + $data, JSON_THROW_ON_ERROR);
            $output->writeln($json, OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch (InvalidArgumentException | LocalizedException $error) {
            $data = [
                'message' => $error->getMessage(),
                'errors' => $error instanceof Rejected ? $error->errors : [],
            ];
            $json = json_encode($data, JSON_THROW_ON_ERROR);
            $output->writeln($json, OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }
    }

    /**
     * Validate the base generation independently of the current pointer.
     *
     * @param InputInterface $input
     * @param int $id
     * @return int
     */
    private function save(InputInterface $input, int $id): int
    {
        $generation = (string)$input->getOption('generation');
        if (!preg_match('/^\d{1,10}$/D', $generation) || !$input->getOption('file')) {
            throw new InvalidArgumentException('Supply --generation, --file and --label.');
        }
        $csv = $this->read((string)$input->getOption('file'), Csv::BYTES);
        $format = $input->getOption('format');
        if ($format !== 'kramkit') {
            $csv = $this->workspace->convert(
                $csv,
                $format,
                (string)$input->getOption('method'),
                (string)$input->getOption('title')
            );
        }
        return $this->workspace->save(
            $id,
            (int)$generation,
            'CLI',
            (string)$input->getOption('label'),
            $csv,
            $this->read($input->getOption('zones'), 262144),
            $this->read($input->getOption('scenarios'), 262144)
        );
    }

    /**
     * Accept only local, size-bounded files.
     *
     * @param string|null $path
     * @param int $limit
     * @return string
     */
    private function read(?string $path, int $limit): string
    {
        if ($path === null) {
            return '';
        }
        if ($path === '' || str_contains($path, '://') || !$this->files->isFile($path)
            || $this->files->stat($path)['size'] > $limit
        ) {
            throw new InvalidArgumentException('Check the CSV file path and size.');
        }
        return $this->files->fileGetContents($path);
    }
}
