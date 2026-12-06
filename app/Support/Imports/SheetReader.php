<?php

namespace App\Support\Imports;

use App\Support\NameNormalizer;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — SheetReader
//  Location: app/Support/Imports/SheetReader.php
//
//  Reads the first sheet of an uploaded file into
//  [sheet row number => [column key => cell text or BadCell]].
//
//  - Row 1 is the header row. Headers are matched to columns by
//    their English or Arabic label (or the field name), in any
//    order. A missing required column stops the import, and so does
//    a filled column whose header matches nothing, because its
//    values would otherwise be dropped without a word. An empty
//    column is ignored whatever its header.
//  - A formula is read as the result Excel saved with the file, the
//    value the user sees. Only the first sheet is loaded, so working
//    it out again would break any reference to another sheet. A cell
//    showing an Excel error comes back as a BadCell.
//  - Empty rows are skipped, and the row number kept is the real one
//    in the sheet, so "row 8" in an error is row 8 in Excel.
//  - Numbers come back as text without ".0" or exponent, so a phone
//    typed into a General cell is not mangled further.
//  - The row count is checked from the file's own index before the
//    sheet is loaded, and only the first MAX_COLUMNS columns are
//    loaded, so a huge file cannot exhaust memory.
// ══════════════════════════════════════════════════════════════════
final class SheetReader
{
    public const MAX_ROWS = 5000;

    /**
     * Rows Excel reports as used can include formatted but empty
     * rows, so the hard stop before loading is well above MAX_ROWS.
     * The real limit is applied to non-empty rows afterwards.
     */
    private const MAX_USED_ROWS = 20000;

    /** Columns loaded from the sheet. The widest template has 5. */
    private const MAX_COLUMNS = 20;

    /**
     * @param  list<ImportColumn>  $columns
     * @return array<int, array<string, string|BadCell|null>>
     */
    public function read(string $path, array $columns): array
    {
        try {
            $reader = IOFactory::createReaderForFile($path);
            $info   = $reader->listWorksheetInfo($path)[0] ?? null;
        } catch (Throwable) {
            throw new ImportFileException(__('imports.errors.unreadable'));
        }

        if (! $info) {
            throw new ImportFileException(__('imports.errors.no_rows'));
        }

        if ($info['totalRows'] > self::MAX_USED_ROWS) {
            throw new ImportFileException(__('imports.errors.too_many_rows', ['max' => self::MAX_ROWS]));
        }

        $grid = $this->grid($this->load($reader, $path, $info['worksheetName']));
        $map  = $this->mapHeaders($grid, $columns);

        $rows = [];
        foreach (array_slice($grid, 1, null, true) as $rowNumber => $cells) {
            $row = [];
            foreach ($map as $position => $key) {
                $row[$key] = $cells[$position] ?? null;
            }

            if (array_filter($row, fn ($value) => $value !== null) === []) {
                continue;
            }

            $rows[$rowNumber] = $row;
        }

        if ($rows === []) {
            throw new ImportFileException(__('imports.errors.no_rows'));
        }

        if (count($rows) > self::MAX_ROWS) {
            throw new ImportFileException(__('imports.errors.too_many_rows', ['max' => self::MAX_ROWS]));
        }

        return $rows;
    }

    private function load(IReader $reader, string $path, string $sheetName): Worksheet
    {
        try {
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);
            $reader->setLoadSheetsOnly([$sheetName]);
            $reader->setReadFilter(new class(self::MAX_COLUMNS, self::MAX_USED_ROWS) implements IReadFilter
            {
                public function __construct(private int $maxColumn, private int $maxRow) {}

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row <= $this->maxRow && Coordinate::columnIndexFromString($columnAddress) <= $this->maxColumn;
                }
            });

            return $reader->load($path)->getSheet(0);
        } catch (Throwable) {
            throw new ImportFileException(__('imports.errors.unreadable'));
        }
    }

    /**
     * Every non-empty cell, keyed by the real sheet row number, then
     * by column position (0 = A).
     *
     * @return array<int, array<int, string|BadCell>>
     */
    private function grid(Worksheet $sheet): array
    {
        $grid = [];

        foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
            [$column, $row] = Coordinate::coordinateFromString($coordinate);
            $value = $this->value($sheet->getCell($coordinate));

            if ($value !== null) {
                $grid[(int) $row][Coordinate::columnIndexFromString($column) - 1] = $value;
            }
        }

        ksort($grid);

        return $grid;
    }

    private function value(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell): string|BadCell|null
    {
        $type  = $cell->getDataType();
        $value = $type === DataType::TYPE_FORMULA ? $cell->getOldCalculatedValue() : $cell->getValue();

        if ($type === DataType::TYPE_ERROR || (is_string($value) && isset(DataType::getErrorCodes()[$value]))) {
            return new BadCell((string) $value);
        }

        if ($type === DataType::TYPE_FORMULA && $value === null) {
            // Saved by a program that does not store formula results.
            return new BadCell((string) $cell->getValue());
        }

        return $this->text($value);
    }

    /**
     * @param  array<int, array<int, string|BadCell>>  $grid
     * @param  list<ImportColumn>  $columns
     * @return array<int, string>  sheet column position => column key
     */
    private function mapHeaders(array $grid, array $columns): array
    {
        $byText = [];
        foreach ($columns as $column) {
            foreach ([$column->key, $column->label('en'), $column->label('ar')] as $text) {
                $byText[HeaderKey::of($text)] = $column->key;
            }
        }

        $headers = $grid[1] ?? [];
        $used    = [];
        foreach (array_slice($grid, 1, null, true) as $cells) {
            $used += $cells;
        }

        $map = [];
        foreach (array_keys($headers + $used) as $position) {
            $header = $headers[$position] ?? null;
            $text   = is_string($header) ? $header : '';
            $key    = $byText[HeaderKey::of($text)] ?? null;

            if ($key !== null && ! in_array($key, $map, true)) {
                $map[$position] = $key;

                continue;
            }

            if (isset($used[$position])) {
                $this->refuseColumn($position, $text, $key !== null, $columns);
            }
        }

        foreach ($columns as $column) {
            if ($column->required && ! in_array($column->key, $map, true)) {
                throw new ImportFileException(
                    __('imports.errors.missing_column', ['column' => $column->label()]),
                    1,
                    $column->label(),
                );
            }
        }

        ksort($map);

        return $map;
    }

    /**
     * @param  list<ImportColumn>  $columns
     */
    private function refuseColumn(int $position, string $header, bool $repeated, array $columns): never
    {
        $name = $header !== '' ? $header : Coordinate::stringFromColumnIndex($position + 1);

        if ($repeated) {
            throw new ImportFileException(__('imports.errors.repeated_column', ['column' => $name]), 1, $name);
        }

        throw new ImportFileException(__('imports.errors.unknown_column', [
            'column'  => $name,
            'allowed' => implode(app()->getLocale() === 'ar' ? '، ' : ', ', array_map(fn (ImportColumn $column) => $column->label(), $columns)),
        ]), 1, $name);
    }

    private function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            $value = sprintf('%.0f', $value);
        } elseif (is_bool($value)) {
            $value = $value ? '1' : '0';
        }

        $value = (string) $value;

        // Spaces Excel cannot show (no-break, zero-width) count as empty.
        if (NameNormalizer::clean($value) === '') {
            return null;
        }

        return preg_replace('/^[\s\x{00A0}\x{200B}-\x{200F}\x{FEFF}]+|[\s\x{00A0}\x{200B}-\x{200F}\x{FEFF}]+$/u', '', $value) ?? trim($value);
    }
}
