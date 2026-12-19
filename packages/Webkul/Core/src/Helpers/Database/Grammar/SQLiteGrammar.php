<?php

namespace Webkul\Core\Helpers\Database\Grammar;

use Webkul\Core\Contracts\DatabaseGrammar;

class SQLiteGrammar implements DatabaseGrammar
{
    public function concat(string ...$parts): string
    {
        return 'CONCAT('.implode(', ', $parts).')';
    }

    public function concatWs(string $separator, string ...$parts): string
    {
        return "CONCAT_WS('{$separator}', ".implode(', ', $parts).')';
    }

    public function groupConcat(
        string $column,
        string $separator = ',',
        bool $distinct = false,
        ?string $orderBy = null,
        string $orderDirection = 'ASC',
    ): string {
        if ($distinct && $separator !== ',') {
            throw new \InvalidArgumentException('SQLite requires the default separator for DISTINCT aggregation.');
        }

        $values = $distinct ? "DISTINCT {$column}" : "{$column}, '{$separator}'";
        $direction = strtoupper($orderDirection) === 'DESC' ? 'DESC' : 'ASC';
        $ordering = $orderBy ? " ORDER BY {$orderBy} {$direction}" : '';

        return "GROUP_CONCAT({$values}{$ordering})";
    }

    public function findInSet(string $needle, string $column): string
    {
        return "INSTR(',' || {$column} || ',', ',' || {$needle} || ',')";
    }

    public function orderByField(string $column, array $values): string
    {
        if ($values === []) {
            return 'CAST(0 AS INTEGER)';
        }

        $positions = [];
        foreach (array_values($values) as $index => $value) {
            $positions[] = 'WHEN '.(int) $value.' THEN '.($index + 1);
        }

        return "CASE {$column} ".implode(' ', $positions).' ELSE 0 END';
    }

    public function caseInsensitiveLike(): string
    {
        return 'LIKE';
    }

    public function caseSensitiveLike(): string
    {
        throw new \LogicException('SQLite does not have a separate case-sensitive LIKE operator.');
    }

    public function castToString(string $expression, int $length = 255): string
    {
        return "CAST({$expression} AS TEXT)";
    }

    public function now(): string
    {
        return 'CURRENT_TIMESTAMP';
    }

    public function dateFormat(string $column, string $format): string
    {
        $sqliteFormat = strtr($format, ['%i' => '%M', '%s' => '%S']);

        return "STRFTIME('{$sqliteFormat}', {$column})";
    }

    public function dateDiff(string $date1, string $date2): string
    {
        return "CAST(JULIANDAY(DATE({$date1})) - JULIANDAY(DATE({$date2})) AS INTEGER)";
    }

    public function extractDatePart(string $part, string $column): string
    {
        $format = match (strtoupper($part)) {
            'MONTH' => '%m',
            'WEEK' => '%W',
            'DAYOFYEAR' => '%j',
            'YEAR' => '%Y',
            'DAY' => '%d',
        };

        return 'CAST('.$this->dateFormat($column, $format).' AS INTEGER)';
    }

    public function monthDay(string $column): string
    {
        return $this->dateFormat($column, '%m-%d');
    }

    public function fromUnixtime(string $column): string
    {
        return "DATETIME({$column}, 'unixepoch')";
    }

    public function jsonExtractText(string $column, string $path): string
    {
        return "CAST(JSON_EXTRACT({$column}, '{$path}') AS TEXT)";
    }

    public function jsonExtractNumeric(string $column, string $path): string
    {
        return "COALESCE(CAST(JSON_EXTRACT({$column}, '{$path}') AS INTEGER), 0)";
    }
}
