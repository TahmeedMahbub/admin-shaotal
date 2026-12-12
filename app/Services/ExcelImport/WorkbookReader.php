<?php

namespace App\Services\ExcelImport;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

/**
 * Reads the product entry template (row 4 = machine column names, data from row 5) and the BDT price sheet of the
 * product export (row 1 = column names, data from row 2).
 * Formulas are never evaluated (the Excel `import_check` column is ignored) and only the known sheets are loaded.
 */
class WorkbookReader
{
    public const HEADER_ROW = 4;

    public const MAX_ROWS = 20004;

    /** The sheet the product export writes; uploading it back updates BDT prices only. */
    public const BDT_SHEET = 'BDT_Prices';

    private const BDT_COLUMNS = [self::BDT_SHEET => [['product_id', 'bdt_price', 'bdt_selling_price'], []]];

    /** Human column titles accepted in place of the machine names. */
    private const ALIASES = ['product id' => 'product_id', 'bdt price' => 'bdt_price', 'bdt selling price' => 'bdt_selling_price'];

    /** sheet => [columns that must exist in the header row, optional columns]. Optional columns may be absent. */
    public const SHEETS = [
        'Products' => [
            ['product_sku', 'name', 'category', 'price', 'has_variants', 'variant_scenario', 'stock_qty', 'availability'],
            ['slug', 'subcategory', 'brand', 'short_description', 'description', 'selling_price', 'badge', 'preorder_release_date',
                'low_stock_threshold', 'size_guide_key', 'source_url', 'visibility', 'status', 'seo_title', 'seo_description',
                'bdt_price', 'bdt_selling_price',
                'material', 'fabric', 'dimensions', 'fit', 'pattern', 'care_instructions'],
        ],
        'Colors' => [['product_sku', 'color_name'], ['hex_code', 'sort_order']],
        'Variants' => [['product_sku', 'color_name', 'size_label', 'stock_qty'], ['variant_sku', 'price_override', 'selling_price_override', 'is_active']],
        'Images' => [['product_sku', 'image_url'], ['alt_text', 'is_main', 'sort_order', 'color_name', 'more_color_names']],
        'Size_Guides' => [['guide_key', 'title', 'status'], ['customer_details', 'admin_details']],
        'Size_Guide_Attributes' => [['guide_key', 'attribute_name', 'attribute_key', 'unit'], ['sort_order']],
        'Size_Guide_Values' => [['guide_key', 'size_label', 'attribute_key', 'measurement_value'], []],
    ];

    /** Sheets that may be missing from the workbook (a new size chart is optional). */
    public const OPTIONAL_SHEETS = ['Size_Guides', 'Size_Guide_Attributes', 'Size_Guide_Values'];

    /** @var list<array{sheet:string,cell:string,row:?int,field:string,message:string,suggestion:?string}> */
    public array $errors = [];

    /**
     * @return array<string,list<array{row:int,v:array<string,mixed>,c:array<string,string>}>> sheet => rows
     *                                                                                         (v = header => value, c = header => column letter)
     */
    public function read(string $path): array
    {
        $this->errors = [];
        $reader = new Xlsx;
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);

        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            $this->errors[] = $this->error('Workbook', 'A1', null, 'File', 'The uploaded file could not be accessed on the server.', 'Try the upload again. If it repeats, contact a developer.');

            return [];
        }
        if (! $this->isZip($path)) {
            $this->errors[] = $this->error('Workbook', 'A1', null, 'File', 'The file is not an Excel .xlsx workbook (it is not a valid .xlsx/ZIP package; it may be an old .xls, a CSV or a renamed file).', 'Open it in Excel, choose File > Save As > Excel Workbook (*.xlsx) and upload that file.');

            return [];
        }

        try {
            $names = $reader->listWorksheetNames($path);
            $bdt = in_array(self::BDT_SHEET, $names, true) && ! in_array('Products', $names, true);
            $layout = $bdt ? self::BDT_COLUMNS : self::SHEETS;
            $headerAt = $bdt ? 1 : self::HEADER_ROW;
            $reader->setLoadSheetsOnly(array_values(array_intersect($names, array_keys($layout))));
            $book = $reader->load($path);
        } catch (\Throwable $e) {
            report($e);
            $this->errors[] = $this->error('Workbook', 'A1', null, 'File', 'The file could not be read as an Excel (.xlsx) workbook: the package is damaged or incomplete.', 'Open it in Excel, save it again as .xlsx and re-upload.');

            return [];
        }

        $out = [];
        foreach ($layout as $name => [$must, $optional]) {
            $sheet = $book->getSheetByName($name);
            if (! $sheet) {
                if (! in_array($name, self::OPTIONAL_SHEETS, true)) {
                    $this->errors[] = $this->error($name, 'A1', null, 'Sheet', "The sheet \"{$name}\" is missing from the workbook.", 'Start from the downloaded template; do not rename or delete its sheets.');
                }
                $out[$name] = [];

                continue;
            }

            $lastCol = $sheet->getHighestColumn();
            $lastRow = $sheet->getHighestRow();
            if ($lastRow > self::MAX_ROWS) {
                $this->errors[] = $this->error($name, 'A'.self::MAX_ROWS, null, 'Rows', 'The sheet has more than '.(self::MAX_ROWS - 4).' rows.', 'Split the import into smaller files.');
                $out[$name] = [];

                continue;
            }

            $headerRow = $sheet->rangeToArray('A'.$headerAt.':'.$lastCol.$headerAt, null, false, false, true)[$headerAt] ?? [];
            $cols = [];
            foreach ($headerRow as $letter => $h) {
                $h = strtolower(trim((string) $h));
                $h = self::ALIASES[$h] ?? $h;
                if ($h !== '' && ! isset($cols[$h])) {
                    $cols[$h] = $letter;
                }
            }
            $missing = array_values(array_diff($must, array_keys($cols)));
            foreach ($missing as $h) {
                $this->errors[] = $this->error($name, 'A'.$headerAt, $headerAt, $h, "Column \"{$h}\" was not found in the header row (row {$headerAt}).", 'Use the headers exactly as supplied; do not rename or delete columns.');
            }
            if ($missing) {
                $out[$name] = [];

                continue;
            }

            $wanted = array_values(array_intersect(array_merge($must, $optional), array_keys($cols)));
            $first = $headerAt + 1;
            $out[$name] = [];
            if ($lastRow < $first) {
                continue;
            }

            $data = $sheet->rangeToArray('A'.$first.':'.$lastCol.$lastRow, null, false, false, true);
            foreach ($data as $rowNo => $cells) {
                $v = [];
                $c = [];
                $any = false;
                foreach ($wanted as $h) {
                    $val = $this->clean($cells[$cols[$h]] ?? null);
                    $v[$h] = $val;
                    $c[$h] = $cols[$h];
                    $any = $any || $val !== null;
                }
                if ($any) {
                    $out[$name][] = ['row' => (int) $rowNo, 'v' => $v, 'c' => $c];
                }
            }
        }
        $book->disconnectWorksheets();

        return $out;
    }

    public function error(string $sheet, string $cell, ?int $row, string $field, string $message, ?string $suggestion = null): array
    {
        return ['sheet' => $sheet, 'cell' => $sheet === 'Workbook' ? $cell : $sheet.'!'.$cell, 'row' => $row, 'field' => $field, 'message' => $message, 'suggestion' => $suggestion];
    }

    /** An .xlsx is a ZIP package that opens cleanly and contains a workbook part. */
    private function isZip(string $path): bool
    {
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return false;
        }
        $ok = $zip->locateName('[Content_Types].xml') !== false;
        $zip->close();

        return $ok;
    }

    private function clean(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = (string) $value; // rich text
        }
        if (is_string($value)) {
            $value = trim(str_replace("\u{00A0}", ' ', $value));

            return $value === '' ? null : $value;
        }

        return $value;
    }

    public static function column(string $letter): int
    {
        return Coordinate::columnIndexFromString($letter);
    }
}
