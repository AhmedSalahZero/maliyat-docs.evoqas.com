<?php

namespace Tests\Feature\Security\Support;

// ══════════════════════════════════════════════════════════════════
//  ForeignRecords  (security test support)
//
//  Creates one bare row of ANY model for a given company, without
//  needing to know that model's required fields. It reads the table's
//  column list and fills every required column with a harmless dummy
//  value, with foreign-key checks switched off for the moment of the
//  insert. The row is only ever used as a "target" that another
//  company's user must not be able to see or change.
//
//  @layer    Test support
// ══════════════════════════════════════════════════════════════════

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ForeignRecords
{
    private static int $counter = 0;

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $overrides  column => value, wins over the dummy values
     * @return array{table: string, id: int}
     */
    public static function create(string $modelClass, int $companyId, array $overrides = []): array
    {
        /** @var Model $model */
        $model = new $modelClass;
        $table = $model->getTable();
        $key = $model->getKeyName();
        $row = [];

        foreach (Schema::getColumns($table) as $column) {
            $name = $column['name'];

            if ($name === $key && ($column['auto_increment'] ?? false)) {
                continue;
            }

            if ($name === 'company_id') {
                $row[$name] = $companyId;

                continue;
            }

            if (array_key_exists($name, $overrides)) {
                continue; // applied below
            }

            // Optional columns stay empty / at their default.
            if (($column['nullable'] ?? false) || $column['default'] !== null || ! empty($column['generation'])) {
                continue;
            }

            $row[$name] = self::dummyFor($column);
        }

        $row = array_merge($row, $overrides);

        Schema::disableForeignKeyConstraints();
        try {
            $id = DB::table($table)->insertGetId($row);
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        return ['table' => $table, 'id' => (int) $id];
    }

    /** The whole stored row, as a comparable string (to prove nothing changed). */
    public static function snapshot(string $table, int $id, string $key = 'id'): string
    {
        $row = DB::table($table)->where($key, $id)->first();

        return $row === null ? 'MISSING' : json_encode($row);
    }

    /** @param array<string, mixed> $column */
    private static function dummyFor(array $column): mixed
    {
        $type = strtolower((string) ($column['type_name'] ?? ''));
        $full = strtolower((string) ($column['type'] ?? ''));
        self::$counter++;

        if (str_contains($full, 'tinyint(1)')) {
            return 0;
        }

        return match (true) {
            $type === 'enum' => self::firstEnumValue($full),
            in_array($type, ['int', 'integer', 'bigint', 'smallint', 'mediumint', 'tinyint', 'year'], true) => 1,
            in_array($type, ['decimal', 'numeric', 'float', 'double', 'real'], true) => 1,
            $type === 'date' => '2026-01-01',
            in_array($type, ['datetime', 'timestamp'], true) => '2026-01-01 00:00:00',
            $type === 'time' => '00:00:00',
            $type === 'json' => '[]',
            default => 'x'.self::$counter, // varchar, char, text … (unique-ish)
        };
    }

    private static function firstEnumValue(string $full): string
    {
        return preg_match("/enum\('([^']*)'/", $full, $m) ? $m[1] : 'x';
    }
}
