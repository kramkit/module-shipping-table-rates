<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Revision;

use Generator;
use KramKit\ShippingTableRates\Model\Engine;
use KramKit\ShippingTableRates\Model\Import\Compiler;
use KramKit\ShippingTableRates\Model\Shipment;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;

class RateBook
{
    public const POINTER = 'kramkit_rate_live';
    public const RULES = 'kramkit_rate_rule';
    public const REVISIONS = 'kramkit_rate_revision';

    /**
     * @param ResourceConnection $resource
     * @param ScopeConfigInterface $config
     * @param Engine $engine
     * @param Compiler $compiler
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $config,
        private readonly Engine $engine,
        private readonly Compiler $compiler
    ) {
    }

    /**
     * Read the active generation directly, independent of Magento configuration cache age.
     *
     * @param int $storeId
     * @return array
     */
    public function state(int $storeId): array
    {
        $db = $this->resource->getConnection();
        $data = $db->fetchRow($db->select()->from($this->resource->getTableName(self::POINTER))
            ->where('store_id = ?', $storeId));
        return ['generation' => (int)($data['generation'] ?? 0), 'active_id' => (int)($data['revision_id'] ?? 0)];
    }

    /**
     * Retain the original inherited Magento configuration until first publication.
     *
     * @param int $storeId
     * @return string
     */
    public function legacy(int $storeId): string
    {
        return (string)$this->config->getValue('carriers/kramkitrates/table', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Pin the current revision once per shipment.
     *
     * @param int $storeId
     * @return Snapshot
     */
    public function snapshot(int $storeId): Snapshot
    {
        return $this->at($storeId, $this->state($storeId)['active_id']);
    }

    /**
     * Bind an operator preview to an existing scoped revision.
     *
     * @param int $storeId
     * @param int $id
     * @return Snapshot
     */
    public function at(int $storeId, int $id): Snapshot
    {
        if ($id === 0) {
            $csv = $this->legacy($storeId);
            return new Snapshot(0, fn(Shipment $shipment) => $this->engine->explain($csv, $shipment));
        }
        return new Snapshot($id, fn(Shipment $shipment, bool $trace) => $this->engine->decide(
            $this->candidates($storeId, $id, $shipment),
            $shipment,
            $trace
        ));
    }

    /**
     * Resolve a single shipment.
     *
     * @param int $storeId
     * @param Shipment $shipment
     * @return array
     */
    public function quote(int $storeId, Shipment $shipment): array
    {
        return $this->snapshot($storeId)->quote($shipment);
    }

    /**
     * Use the same version as checkout for Magento service selectors.
     *
     * @param int $storeId
     * @return array
     */
    public function methods(int $storeId): array
    {
        $id = $this->state($storeId)['active_id'];
        if (!$id) {
            return $this->engine->methods($this->legacy($storeId));
        }
        $db = $this->resource->getConnection();
        $json = $db->fetchOne($db->select()->from($this->resource->getTableName(self::REVISIONS), 'services')
            ->where('revision_id = ?', $id)->where('store_id = ?', $storeId));
        return $json ? json_decode($json, true, 4, JSON_THROW_ON_ERROR) : [];
    }

    /**
     * Keep storefront text separate from the matching conditions.
     *
     * @param int $storeId
     * @return array
     */
    public function descriptions(int $storeId): array
    {
        $value = $this->config->getValue('carriers/kramkitrates/descriptions', ScopeInterface::SCOPE_STORE, $storeId);
        $result = [];
        foreach (preg_split('/\R/u', (string)$value) as $line) {
            [$method, $text] = array_pad(array_map('trim', explode('=', $line, 2)), 2, '');
            if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $method)
                && mb_strlen($text) <= 160 && !preg_match('/[<>\x00-\x1f]/', $text)
            ) {
                $result[$method] = $text;
            }
        }
        return $result;
    }

    /**
     * Only visit exact, prefix and width-specific range buckets for this address.
     *
     * @param int $storeId
     * @param int $id
     * @param Shipment $shipment
     * @return Generator
     */
    private function candidates(int $storeId, int $id, Shipment $shipment): Generator
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from(
            ['r' => $this->resource->getTableName(self::RULES)],
            ['source_line', 'payload', 'exclusions']
        )->joinInner(
            ['v' => $this->resource->getTableName(self::REVISIONS)],
            'r.revision_id = v.revision_id',
            []
        )->where('r.revision_id = ?', $id)
            ->where('v.store_id = ?', $storeId)
            ->where('r.country IN (?)', ['*', $shipment->country])
            ->where('r.group_code IN (?)', ['*', (string)$shipment->group])
            ->where('r.postal_key IN (?)', $this->keys($shipment->postcode))
            ->order('r.position ASC');
        if ($shipment->region !== '') {
            $select->where('r.region IN (?)', ['*', $shipment->region]);
        }
        $cursor = $db->query($select);
        while ($record = $cursor->fetch()) {
            yield $this->compiler->hydrate($record['payload'], (int)$record['source_line'], $record['exclusions']);
        }
    }

    /**
     * An incomplete address reads one representative per otherwise identical set of conditions.
     *
     * @param string $postal
     * @return array
     */
    private function keys(string $postal): array
    {
        if ($postal === '') {
            return ['^', '?'];
        }
        $keys = ['=' . $postal];
        $numeric = preg_match('/^\d+$/D', $postal);
        $width = strlen($postal);
        for ($i = 0; $i <= $width; ++$i) {
            $part = substr($postal, 0, $i);
            $keys[] = '^' . $part;
            if ($numeric) {
                $keys[] = 'r' . $width . ':' . $part;
            }
        }
        return $keys;
    }
}
