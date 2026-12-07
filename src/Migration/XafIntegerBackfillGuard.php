<?php

declare(strict_types=1);

namespace App\Migration;

final class XafIntegerBackfillGuard
{
    /**
     * @param array<array{id:mixed, amount:mixed}> $rows
     */
    public static function assertRowsAreIntegral(string $table, string $column, array $rows): void
    {
        $fractionalRows = array_filter(
            $rows,
            static fn (array $row): bool => !preg_match('/^[+-]?\d+(?:\.0+)?$/D', trim((string) $row['amount'])),
        );
        if ($fractionalRows === []) {
            return;
        }

        $details = array_map(static function (array $row): string {
            return sprintf('id=%s value=%s', (string) $row['id'], (string) $row['amount']);
        }, $fractionalRows);

        throw new \RuntimeException(sprintf(
            'Migration XAF bloquée: valeurs non entières dans %s.%s (%s).',
            $table,
            $column,
            implode(', ', $details),
        ));
    }
}
