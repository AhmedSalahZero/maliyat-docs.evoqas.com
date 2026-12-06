<?php

namespace App\Support\Imports;

use App\Models\Company;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — TemplateBuilder
//  Location: app/Support/Imports/TemplateBuilder.php
//
//  The empty Excel file a user downloads, fills in and uploads.
//
//  Sheet 1 holds the data: one header row in the user's language,
//  nothing else, so there is no example row to forget to delete.
//  Sheet 2 explains each column. Formats and dropdowns are set on
//  whole columns, not cell by cell, so the file does not look
//  thousands of rows long to the reader.
// ══════════════════════════════════════════════════════════════════
final class TemplateBuilder
{
    public function download(string $entity, EntityImporter $importer, Company $company): StreamedResponse
    {
        $book    = $this->build($importer, $company);
        $fileName = "{$entity}-template.xlsx";

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function build(EntityImporter $importer, Company $company): Spreadsheet
    {
        $rtl     = app()->getLocale() === 'ar';
        $columns = $importer->columns($company);
        $book    = new Spreadsheet;

        $data = $book->getActiveSheet();
        $data->setTitle(mb_substr(__('imports.template.data_sheet'), 0, 31));
        $data->setRightToLeft($rtl);
        $data->freezePane('A2');

        foreach ($columns as $index => $column) {
            $letter = Coordinate::stringFromColumnIndex($index + 1);

            $data->setCellValue("{$letter}1", $column->label());
            $data->getColumnDimension($letter)->setWidth(28);

            if ($column->isText()) {
                $data->getStyle("{$letter}:{$letter}")->getNumberFormat()->setFormatCode('@');
            }

            if ($column->options) {
                $data->setDataValidation("{$letter}2:{$letter}1048576", $this->dropdown($column));
            }
        }

        $last = Coordinate::stringFromColumnIndex(count($columns));
        $data->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $data->getStyle("A1:{$last}1")->getFill()->setFillType('solid')->getStartColor()->setRGB('E8EEF5');

        $this->instructions($book->createSheet(), $columns, $rtl);
        $book->setActiveSheetIndex(0);

        return $book;
    }

    private function dropdown(ImportColumn $column): DataValidation
    {
        $labels = array_map(fn ($value) => $column->optionLabel($value), array_keys($column->options));

        $validation = new DataValidation;
        $validation->setType(DataValidation::TYPE_LIST);
        $validation->setErrorStyle(DataValidation::STYLE_STOP);
        $validation->setAllowBlank(true);
        // PhpSpreadsheet inverts this when writing (Writer/Xlsx/Worksheet.php),
        // so true here is what shows the in-cell arrow in Excel.
        $validation->setShowDropDown(true);
        $validation->setShowErrorMessage(true);
        $validation->setErrorTitle($column->label());
        $validation->setError(__('imports.template.pick_from_list'));
        $validation->setFormula1('"'.implode(',', $labels).'"');

        return $validation;
    }

    /**
     * @param  list<ImportColumn>  $columns
     */
    private function instructions(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, array $columns, bool $rtl): void
    {
        $sheet->setTitle(mb_substr(__('imports.template.help_sheet'), 0, 31));
        $sheet->setRightToLeft($rtl);

        $sheet->fromArray([
            __('imports.template.help_column'),
            __('imports.template.help_required'),
            __('imports.template.help_notes'),
        ], null, 'A1');
        $sheet->getStyle('A1:C1')->getFont()->setBold(true);

        $row = 2;
        foreach ($columns as $column) {
            $notes = __("imports.help.{$column->key}");
            if ($column->options) {
                $notes .= ' '.implode(' / ', array_map(fn ($value) => $column->optionLabel($value), array_keys($column->options)));
            }

            $sheet->fromArray([
                $column->label(),
                $column->required ? __('imports.template.yes') : __('imports.template.no'),
                trim($notes),
            ], null, "A{$row}");
            $row++;
        }

        $row++;
        foreach (['rule_all_or_nothing', 'rule_unique', 'rule_max_rows'] as $rule) {
            $sheet->setCellValue("A{$row}", __("imports.template.{$rule}", ['max' => SheetReader::MAX_ROWS]));
            $row++;
        }

        $sheet->getColumnDimension('A')->setWidth(24);
        $sheet->getColumnDimension('B')->setWidth(12);
        $sheet->getColumnDimension('C')->setWidth(70);
    }
}
