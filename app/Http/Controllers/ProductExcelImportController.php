<?php

namespace App\Http\Controllers;

use App\Services\ExcelImport\ProductWorkbookImporter;
use App\Services\ExcelImport\ProductWorkbookValidator;
use App\Services\ExcelImport\WorkbookReader;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Bulk product import from the Shaotal product entry workbook: validate everything first, then import atomically. */
class ProductExcelImportController extends Controller
{
    private const TEMPLATE = 'templates/Shaotal_Product_Entry_Template.xlsx';

    private const RESULT_TTL = 3600;

    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function index()
    {
        return view('products.excel-import');
    }

    public function template()
    {
        return response()->download(resource_path(self::TEMPLATE), 'Shaotal_Product_Entry_Template.xlsx', ['Content-Type' => self::XLSX]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:10240'],
        ], [
            'file.required' => 'Choose the filled-in Excel (.xlsx) file to upload.',
            'file.mimes' => 'The file must be an Excel workbook (.xlsx).',
            'file.max' => 'The file is larger than 10 MB.',
            'file.uploaded' => 'The file could not be uploaded (check its size and try again).',
        ]);

        set_time_limit(0);
        $lock = Cache::lock('product-excel-import', 900);
        if (! $lock->get()) {
            return back()->with('error', 'Another Excel import is running. Wait for it to finish and try again.');
        }

        $file = $request->file('file');
        $originalName = $file->getClientOriginalName();
        $workPath = null;
        try {
            $reader = new WorkbookReader;
            $workPath = $this->workingCopy($file);
            $sheets = $workPath ? $reader->read($workPath) : [];
            if (! $workPath) {
                $reader->errors[] = $reader->error('Workbook', 'A1', null, 'File', 'The uploaded file could not be stored on the server for reading.', 'Try the upload again. If it repeats, contact a developer (check storage/app/private permissions).');
            }

            $validator = new ProductWorkbookValidator($reader);
            $errors = $reader->errors ?: $validator->validate($sheets);

            $result = ['file' => $originalName, 'at' => now()->toDateTimeString()];
            if ($errors) {
                $result += ['ok' => false, 'errors' => $errors];
            } else {
                try {
                    $totals = (new ProductWorkbookImporter)->import($validator->plan);
                    $result += ['ok' => true, 'totals' => $totals, 'stats' => $validator->plan['stats']];
                } catch (\Throwable $e) {
                    report($e);
                    $reason = Str::limit((string) strtok($e->getMessage(), "\n"), 220);
                    $result += ['ok' => false, 'errors' => [$reader->error('Workbook', 'A1', null, 'Import', "The import failed while saving and was rolled back completely; nothing was imported. ({$reason})", 'Fix the cause and upload again. If it repeats, contact a developer.')]];
                }
            }
        } finally {
            if ($workPath && is_file($workPath)) {
                @unlink($workPath);
            }
            $lock->release();
        }

        $token = Str::random(32);
        Cache::put($this->key($token), $result, self::RESULT_TTL);

        return redirect()->route('products.excel-import.result', $token);
    }

    public function result(string $token)
    {
        $result = Cache::get($this->key($token));
        abort_if(! $result, 404, 'This import result has expired. Upload the file again.');

        return view('products.excel-import-result', ['r' => $result, 'token' => $token]);
    }

    public function errors(string $token): StreamedResponse
    {
        $result = Cache::get($this->key($token));
        abort_if(! $result || ($result['ok'] ?? true), 404);

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Validation errors');
        foreach (['Sheet', 'Cell', 'Row', 'Field', 'Error', 'Suggested correction'] as $i => $h) {
            $sheet->setCellValueExplicit([$i + 1, 1], $h, DataType::TYPE_STRING);
        }
        foreach ($result['errors'] as $n => $e) {
            foreach ([$e['sheet'], $e['cell'], $e['row'], $e['field'], $e['message'], $e['suggestion']] as $i => $val) {
                // Always text: user-supplied cell contents must never be read back as a formula.
                $sheet->setCellValueExplicit([$i + 1, $n + 2], (string) $val, DataType::TYPE_STRING);
            }
        }
        $sheet->getStyle('A1:F1')->getFont()->setBold(true);
        $sheet->getStyle('A1:F1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F3E7D3');
        foreach (['A' => 22, 'B' => 18, 'C' => 7, 'D' => 22, 'E' => 70, 'F' => 60] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }
        $sheet->getStyle('E:F')->getAlignment()->setWrapText(true);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:F'.(count($result['errors']) + 1));

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, 'product-import-errors-'.now()->format('Ymd-His').'.xlsx', ['Content-Type' => self::XLSX]);
    }

    /**
     * Moves the upload into private app storage under a random name and returns that path (null on failure).
     * PHP's temp upload may sit in a folder the account cannot list (Laragon/Apache uses C:\Windows\Temp), where
     * realpath()/getRealPath() return false even though the file is readable; move() uses move_uploaded_file()
     * on the original path, so it works there. The copy is deleted after reading.
     */
    private function workingCopy(UploadedFile $file): ?string
    {
        $dir = storage_path('app/private/excel-imports');
        try {
            File::ensureDirectoryExists($dir, 0700);
            $moved = $file->move($dir, Str::random(40).'.xlsx');

            return is_readable($moved->getPathname()) ? $moved->getPathname() : null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    private function key(string $token): string
    {
        return 'product-excel-import:'.auth('admin')->id().':'.preg_replace('/[^A-Za-z0-9]/', '', $token);
    }
}
