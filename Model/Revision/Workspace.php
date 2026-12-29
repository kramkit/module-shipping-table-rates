<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Revision;

use InvalidArgumentException;
use KramKit\ShippingTableRates\Model\Import\Compiler;
use KramKit\ShippingTableRates\Model\Import\Csv;
use KramKit\ShippingTableRates\Model\Import\NativeConverter;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;

class Workspace
{
    /**
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $stores
     * @param RateBook $book
     * @param Compiler $compiler
     * @param NativeConverter $converter
     * @param Scenarios $scenarios
     * @param Csv $sources
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly RateBook $book,
        private readonly Compiler $compiler,
        private readonly NativeConverter $converter,
        private readonly Scenarios $scenarios,
        private readonly Csv $sources
    ) {
    }

    /**
     * Validate an explicit storefront context for every Admin and CLI operation.
     *
     * @param int $store
     * @return void
     */
    public function checkStore(int $store): void
    {
        if ($store <= 0 || !$this->stores->getStore($store)->isActive()) {
            throw new InvalidArgumentException('Choose an active store view.');
        }
    }

    /**
     * Return a stored revision or the currently effective table, including scoped history.
     *
     * @param int $store
     * @param int $id
     * @return array
     */
    public function load(int $store, int $id = 0): array
    {
        $this->checkStore($store);
        $db = $this->resource->getConnection();
        $state = $this->book->state($store);
        $id = $id ?: $state['active_id'];
        $row = $id ? $this->revision($store, $id) : ['csv' => $this->book->legacy($store)];
        $history = $db->fetchAll($db->select()->from($this->resource->getTableName(RateBook::REVISIONS), [
            'id' => 'revision_id', 'label', 'created_at', 'status', 'author', 'base_generation',
            'reviewer', 'approved_at', 'publisher', 'published_at',
        ])->where('store_id = ?', $store)->order('revision_id DESC'));
        return $state + [
            'csv' => $row['csv'],
            'zones' => $row['zones'] ?? '',
            'scenarios' => $row['scenarios'] ?? '',
            'history' => $history,
        ];
    }

    /**
     * Resolve native two- and three-letter ISO codes from Magento Directory.
     *
     * @param string $csv
     * @param string $format
     * @param string $method
     * @param string $title
     * @return string
     */
    public function convert(string $csv, string $format, string $method, string $title): string
    {
        $db = $this->resource->getConnection();
        $codes = [];
        foreach ($db->fetchAll($db->select()->from($this->resource->getTableName('directory_country'))) as $row) {
            if ($row['iso3_code']) {
                $codes[$row['iso3_code']] = $row['country_id'];
            }
            $codes[$row['country_id']] = $row['country_id'];
        }
        return $this->converter->convert($csv, $format, $method, $title, $codes);
    }

    /**
     * Save an immutable draft with its entire index. A rejection rolls back every inserted batch.
     *
     * @param int $store
     * @param int $generation
     * @param string $actor
     * @param string $label
     * @param string $csv
     * @param string $zones
     * @param string $scenarios
     * @return int
     */
    public function save(
        int $store,
        int $generation,
        string $actor,
        string $label,
        string $csv,
        string $zones,
        string $scenarios
    ): int {
        $this->checkStore($store);
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 80 || preg_match('/[\x00-\x1f<>]/', $label)) {
            throw new InvalidArgumentException('Enter a plain revision name of up to 80 characters.');
        }
        if ($generation !== $this->book->state($store)['generation']) {
            throw new InvalidArgumentException('The active revision has changed. Reload before saving a new draft.');
        }
        $this->sources->validateSource($csv);
        $this->sources->validateSource($zones, true);
        $this->scenarios->parse($scenarios);
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(RateBook::REVISIONS);
        $rules = $this->resource->getTableName(RateBook::RULES);
        $db->beginTransaction();
        try {
            $db->insert($table, [
                'store_id' => $store,
                'label' => $label,
                'author' => $actor,
                'status' => 'draft',
                'base_generation' => $generation,
                'base_digest' => $generation ? '' : hash('sha256', $this->book->legacy($store)),
                'csv' => $csv,
                'zones' => $zones,
                'scenarios' => $scenarios,
                'diagnostics' => '[]',
                'services' => '{}',
            ]);
            $id = (int)$db->lastInsertId($table);
            $batch = $unknown = [];
            $report = $this->compiler->build(
                $csv,
                $zones,
                function (array $rule) use ($db, $rules, $id, &$batch, &$unknown): void {
                    $rule['revision_id'] = $id;
                    $batch[] = $rule;
                    if ($rule['postal_key'] !== '^') {
                        // Collapse equivalent missing-postcode candidates without changing eligibility.
                        $fields = json_decode($rule['payload'], true, 8, JSON_THROW_ON_ERROR);
                        $fields[4] = '';
                        $signature = hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR) . $rule['exclusions']);
                        if (!isset($unknown[$signature])) {
                            $unknown[$signature] = true;
                            $rule['postal_key'] = '?';
                            $rule['position'] += 100000;
                            $batch[] = $rule;
                        }
                    }
                    if (count($batch) >= 250) {
                        $db->insertMultiple($rules, $batch);
                        $batch = [];
                    }
                }
            );
            if ($batch) {
                $db->insertMultiple($rules, $batch);
            }
            $db->update($table, [
                'services' => json_encode($report['services'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'diagnostics' => json_encode($report['warnings'], JSON_THROW_ON_ERROR),
            ], ['revision_id = ?' => $id]);
            $db->commit();
            return $id;
        } catch (\Throwable $failure) {
            $db->rollBack();
            throw $failure;
        }
    }

    /**
     * Run stored assertions against both indexed revisions without changing either one.
     *
     * @param int $store
     * @param int $id
     * @return array
     */
    public function compare(int $store, int $id): array
    {
        $this->checkStore($store);
        $row = $this->revision($store, $id);
        return $this->scenarios->compare(
            $this->book->snapshot($store),
            $this->book->at($store, $id),
            $row['scenarios'],
            json_decode($row['diagnostics'], true, 8, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Review the immutable content and update its state under the store generation lock.
     *
     * @param int $store
     * @param int $id
     * @param int $generation
     * @param string $actor
     * @param bool $publish
     * @return void
     */
    public function transition(int $store, int $id, int $generation, string $actor, bool $publish): void
    {
        $this->checkStore($store);
        if (!$publish) {
            $summary = $this->compare($store, $id)['summary'];
            if (!$summary['scenarios'] || $summary['failures']) {
                throw new InvalidArgumentException('Approval requires scenarios with no failed checks.');
            }
        }
        $db = $this->resource->getConnection();
        $live = $this->resource->getTableName(RateBook::POINTER);
        $table = $this->resource->getTableName(RateBook::REVISIONS);
        $db->beginTransaction();
        try {
            $db->insertOnDuplicate($live, ['store_id' => $store], ['store_id']);
            $current = (int)$db->fetchOne($db->select()->from($live, 'generation')
                ->where('store_id = ?', $store)->forUpdate(true));
            $row = $this->revision($store, $id, true);
            if ($generation !== $current || (int)$row['base_generation'] !== $current
                || (!$current && $row['base_digest'] !== hash('sha256', $this->book->legacy($store)))
            ) {
                throw new InvalidArgumentException('The active table changed. Copy the revision and review it again.');
            }
            if ($row['status'] !== ($publish ? 'approved' : 'draft')) {
                throw new InvalidArgumentException('Revision status changed. Reload the page.');
            }
            $values = $publish
                ? ['status' => 'published', 'publisher' => $actor, 'published_at' => gmdate('Y-m-d H:i:s')]
                : ['status' => 'approved', 'reviewer' => $actor, 'approved_at' => gmdate('Y-m-d H:i:s')];
            $db->update($table, $values, ['revision_id = ?' => $id]);
            if ($publish) {
                $db->update($live, [
                    'revision_id' => $id,
                    'generation' => $current + 1,
                ], ['store_id = ?' => $store]);
            }
            $db->commit();
        } catch (\Throwable $failure) {
            $db->rollBack();
            throw $failure;
        }
    }

    /**
     * Resolve a revision only inside its original store.
     *
     * @param int $store
     * @param int $id
     * @param bool $lock
     * @return array
     */
    private function revision(int $store, int $id, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(RateBook::REVISIONS))
            ->where('store_id = ?', $store)->where('revision_id = ?', $id);
        $row = $db->fetchRow($lock ? $query->forUpdate(true) : $query);
        if (!$row) {
            throw new InvalidArgumentException('Select a revision belonging to this store view.');
        }
        return $row;
    }
}
