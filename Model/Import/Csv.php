<?php

declare(strict_types=1);

namespace KramKit\ShippingTableRates\Model\Import;

use Generator;
use InvalidArgumentException;

class Csv
{
    public const BYTES = 12582912;
    public const LIMIT = 100000;

    /**
     * Reject invalid input before storing the original source.
     *
     * @param string $source
     * @param bool $small
     * @return void
     */
    public function validateSource(string $source, bool $small = false): void
    {
        if (strlen($source) > ($small ? 262144 : self::BYTES) || !mb_check_encoding($source, 'UTF-8')) {
            throw new InvalidArgumentException('Check the file size and UTF-8 encoding.');
        }
    }

    /**
     * Yield one bounded physical record at a time, including the header.
     *
     * @param string $source
     * @param bool $small
     * @return Generator
     */
    public function records(string $source, bool $small = false): Generator
    {
        $length = strlen($source);
        $this->validateSource($source, $small);
        $offset = str_starts_with($source, "\xEF\xBB\xBF") ? 3 : 0;
        $line = $count = 0;
        while ($offset < $length) {
            $size = strcspn($source, "\r\n", $offset);
            $line++;
            if ($size > 1024) {
                throw new Rejected([['row' => $line, 'message' => 'A record exceeds 1,024 bytes.']]);
            }
            $value = substr($source, $offset, $size);
            $offset += $size;
            $offset += substr($source, $offset, 2) === "\r\n" ? 2 : 1;
            if ($line !== 1 && trim($value, ' ') === '') {
                continue;
            }
            if (++$count > ($small ? 1001 : self::LIMIT + 1)) {
                throw new InvalidArgumentException('The table contains too many records.');
            }
            if (preg_match('/[\x00-\x1f\x7f]/', $value)
                || !preg_match('/^(?:"(?:[^"]|"")*"|[^",]*)(?:,(?:"(?:[^"]|"")*"|[^",]*))*$/D', $value)
            ) {
                throw new Rejected([['row' => $line, 'message' => 'Invalid quoting or control characters.']]);
            }
            yield $line => array_map('trim', str_getcsv($value, ',', '"', ''));
        }
    }

    /**
     * Validate the contracted column names and yield associative data records.
     *
     * @param string $source
     * @param string $header
     * @param bool $small
     * @return Generator
     */
    public function rows(string $source, string $header, bool $small = false): Generator
    {
        $keys = explode(',', $header);
        foreach ($this->records($source, $small) as $line => $values) {
            if ($line === 1) {
                if ($values !== $keys) {
                    throw new Rejected([['row' => 1, 'message' => 'Expected header ' . $header]]);
                }
                continue;
            }
            if (count($values) !== count($keys)) {
                throw new Rejected([['row' => $line, 'message' => 'Expected ' . count($keys) . ' fields.']]);
            }
            yield $line => array_combine($keys, $values);
        }
    }

    /**
     * Write one interoperable CSV record.
     *
     * @param array $row
     * @return string
     */
    public function encode(array $row): string
    {
        $data = [];
        foreach ($row as $value) {
            $value = (string)$value;
            $data[] = strpbrk($value, ",\"\n\r") === false ? $value : '"' . str_replace('"', '""', $value) . '"';
        }
        return implode(',', $data) . "\n";
    }
}
