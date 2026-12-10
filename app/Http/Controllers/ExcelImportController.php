<?php

namespace App\Http\Controllers;

use App\Models\ExcelConfig;
use App\Models\ExcelImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ExcelImportController extends Controller
{
    /**
     * Get all imported Excel files.
     */
    public function index()
    {
        $imports = ExcelImport::latest()->get();

        return response()->json([
            'data' => $imports,
        ]);
    }

    public function getConfig(Request $request)
    {
        $request->validate([
            'table_name' => 'required|string',
            'unique_field_name' => 'nullable|string',
        ]);

        $query = ExcelConfig::where(
            'table_name',
            $request->table_name
        );

        if ($request->filled('unique_field_name')) {
            $query->where(
                'unique_field_name',
                $request->unique_field_name
            );
        }

        $configs = $query
            ->where('on_screen', '!=', 'Hidden')
            ->orderBy('screen_sequence')
            ->get();

        return response()->json([
            'data' => $configs,
        ]);
    }

    /**
     * Upload and import an Excel file.
     */
    public function store(Request $request)
    {
        /*
        |--------------------------------------------------------------------------
        | Validate file
        |--------------------------------------------------------------------------
        */

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv|max:51200',
        ]);

        $file = $request->file('file');

        /*
        |--------------------------------------------------------------------------
        | Get original filename
        |--------------------------------------------------------------------------
        */

        $originalName = $file->getClientOriginalName();

        /*
        |--------------------------------------------------------------------------
        | Generate dynamic table name
        |--------------------------------------------------------------------------
        */

        $tableName = Str::snake(
            pathinfo($originalName, PATHINFO_FILENAME)
        );

        if (empty($tableName)) {
            return response()->json([
                'message' => 'Invalid Excel filename.',
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Make table name unique
        |--------------------------------------------------------------------------
        */

        $baseTableName = $tableName;
        $counter = 1;

        while (Schema::hasTable($tableName)) {
            $tableName = $baseTableName.'_'.$counter;
            $counter++;
        }

        /*
        |--------------------------------------------------------------------------
        | Load Excel workbook
        |--------------------------------------------------------------------------
        */

        $spreadsheet = IOFactory::load(
            $file->getRealPath()
        );

        $worksheetNames = $spreadsheet->getSheetNames();

        if (empty($worksheetNames)) {
            return response()->json([
                'message' => 'The Excel file does not contain any sheets.',
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Find Data and Config sheets
        |--------------------------------------------------------------------------
        */

        $configSheetIndex = null;
        $dataSheetIndex = null;

        foreach ($worksheetNames as $index => $sheetName) {

            $normalizedSheetName = strtolower(
                trim($sheetName)
            );

            if (
                Str::endsWith(
                    $normalizedSheetName,
                    '(config)'
                )
            ) {
                $configSheetIndex = $index;
            }

            if (
                Str::endsWith(
                    $normalizedSheetName,
                    '(data)'
                )
            ) {
                $dataSheetIndex = $index;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Make sure Data sheet exists
        |--------------------------------------------------------------------------
        */

        if ($dataSheetIndex === null) {
            return response()->json([
                'message' => 'The Excel file does not contain a Data sheet.',
                'sheets' => $worksheetNames,
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Get Data worksheet
        |--------------------------------------------------------------------------
        */

        $dataWorksheet = $spreadsheet->getSheet(
            $dataSheetIndex
        );

        $dataHighestRow =
            $dataWorksheet->getHighestRow();

        $dataHighestColumn =
            $dataWorksheet->getHighestColumn();

        $dataColumnCount =
            Coordinate::columnIndexFromString(
                $dataHighestColumn
            );

        /*
        |--------------------------------------------------------------------------
        | Check Data sheet
        |--------------------------------------------------------------------------
        */

        if (
            $dataHighestRow < 1 ||
            $dataColumnCount < 1
        ) {
            return response()->json([
                'message' => 'The Data sheet does not contain any data.',
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Generate Data headers
        |--------------------------------------------------------------------------
        */

        $headers = [];

        for (
            $column = 1;
            $column <= $dataColumnCount;
            $column++
        ) {

            $cellCoordinate =
                Coordinate::stringFromColumnIndex(
                    $column
                ).'1';

            $cell =
                $dataWorksheet->getCell(
                    $cellCoordinate
                );

            /*
            |--------------------------------------------------------------------------
            | Get calculated value
            |--------------------------------------------------------------------------
            */

            $header =
                $cell->getCalculatedValue();

            $header =
                trim((string) $header);

            if ($header === '') {
                $header =
                    'column_'.$column;
            }

            $header =
                Str::snake($header);

            /*
            |--------------------------------------------------------------------------
            | Prevent conflict with Laravel primary key
            |--------------------------------------------------------------------------
            */

            if ($header === 'id') {
                $header = 'excel_id';
            }

            if ($header === '') {
                $header =
                    'column_'.$column;
            }

            $headers[] = $header;
        }

        /*
        |--------------------------------------------------------------------------
        | Make headers unique
        |--------------------------------------------------------------------------
        */

        $headers =
            $this->makeUniqueHeaders(
                $headers
            );

        /*
        |--------------------------------------------------------------------------
        | Create import metadata
        |--------------------------------------------------------------------------
        */

        $import = ExcelImport::create([
            'original_filename' => $originalName,

            'table_name' => $tableName,

            'columns' => $headers,

            'row_count' => 0,
        ]);

        /*
        |--------------------------------------------------------------------------
        | SAVE CONFIG SHEET
        |--------------------------------------------------------------------------
        */

        if ($configSheetIndex !== null) {

            $configWorksheet =
                $spreadsheet->getSheet(
                    $configSheetIndex
                );

            $configHighestRow =
                $configWorksheet->getHighestRow();

            $configHighestColumn =
                $configWorksheet->getHighestColumn();

            $configColumnCount =
                Coordinate::columnIndexFromString(
                    $configHighestColumn
                );

            /*
            |--------------------------------------------------------------------------
            | Get Config headers
            |--------------------------------------------------------------------------
            */

            $configHeaders = [];

            for (
                $column = 1;
                $column <= $configColumnCount;
                $column++
            ) {

                $cellCoordinate =
                    Coordinate::stringFromColumnIndex(
                        $column
                    ).'1';

                $cell =
                    $configWorksheet->getCell(
                        $cellCoordinate
                    );

                /*
                |--------------------------------------------------------------------------
                | Get calculated header value
                |--------------------------------------------------------------------------
                */

                $header =
                    $cell->getCalculatedValue();

                $header =
                    trim((string) $header);

                if ($header === '') {
                    $header =
                        'column_'.$column;
                }

                $header =
                    Str::snake($header);

                $configHeaders[] =
                    $header;
            }

            /*
            |--------------------------------------------------------------------------
            | Make Config headers unique
            |--------------------------------------------------------------------------
            */

            $configHeaders =
                $this->makeUniqueHeaders(
                    $configHeaders
                );

            /*
            |--------------------------------------------------------------------------
            | Process Config rows
            |--------------------------------------------------------------------------
            */

            for (
                $rowNumber = 2;
                $rowNumber <= $configHighestRow;
                $rowNumber++
            ) {

                $config = [];

                for (
                    $column = 1;
                    $column <= $configColumnCount;
                    $column++
                ) {

                    $header =
                        $configHeaders[$column - 1];

                    $cellCoordinate =
                        Coordinate::stringFromColumnIndex(
                            $column
                        ).$rowNumber;

                    $cell =
                        $configWorksheet->getCell(
                            $cellCoordinate
                        );

                    /*
                    |--------------------------------------------------------------------------
                    | IMPORTANT
                    |--------------------------------------------------------------------------
                    |
                    | getCalculatedValue() evaluates formulas.
                    |
                    | Example:
                    |
                    | Excel:
                    | =A2+1
                    |
                    | Saved value:
                    | 2
                    |
                    */

                    $value =
                        $cell->getCalculatedValue();

                    /*
                    |--------------------------------------------------------------------------
                    | Convert arrays / objects to JSON
                    |--------------------------------------------------------------------------
                    */

                    if (
                        is_array($value) ||
                        is_object($value)
                    ) {
                        $value =
                            json_encode($value);
                    }

                    $config[$header] =
                        $value;
                }

                /*
                |--------------------------------------------------------------------------
                | Skip completely empty rows
                |--------------------------------------------------------------------------
                */

                $hasValue = false;

                foreach ($config as $value) {

                    if (
                        $value !== null &&
                        $value !== ''
                    ) {
                        $hasValue = true;
                        break;
                    }
                }

                if (! $hasValue) {
                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | Screen Sequence
                |--------------------------------------------------------------------------
                */

                $screenSequence =
                    $config['screen_sequence']
                    ?? null;

                if (
                    $screenSequence !== null &&
                    $screenSequence !== ''
                ) {

                    $screenSequence =
                        (int) $screenSequence;
                } else {

                    $screenSequence = null;
                }

                /*
                |--------------------------------------------------------------------------
                | Save Config
                |--------------------------------------------------------------------------
                */

                ExcelConfig::create([
                    'excel_import_id' => $import->id,

                    'table_name' => $tableName,

                    'screen_sequence' => $screenSequence,

                    'unique_field_name' => $config['unique_field_name'] ?? null,

                    'mandatory' => $config['mandatory'] ?? null,

                    'is_unique' => $config['unique'] ?? null,

                    'core_or_addon' => $config['core_or_addon'] ?? null,

                    'data_type' => $config['data_type'] ?? null,

                    'spec' => $config['spec'] ?? null,

                    'on_screen' => $config['on_screen'] ?? null,

                    'screen_name' => $config['screen_name'] ?? null,

                    'default_value' => $config['default'] ?? null,
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Create Dynamic Data Table
        |--------------------------------------------------------------------------
        */

        Schema::create(
            $tableName,
            function ($table) use ($headers) {

                $table->id();

                foreach ($headers as $header) {
                    $table
                        ->text($header)
                        ->nullable();
                }

                $table->timestamps();
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Import Data rows
        |--------------------------------------------------------------------------
        */

        $data = [];

        for (
            $rowNumber = 2;
            $rowNumber <= $dataHighestRow;
            $rowNumber++
        ) {

            $record = [];

            foreach (
                $headers as $index => $header
            ) {

                $columnNumber =
                    $index + 1;

                $cellCoordinate =
                    Coordinate::stringFromColumnIndex(
                        $columnNumber
                    ).$rowNumber;

                $cell =
                    $dataWorksheet->getCell(
                        $cellCoordinate
                    );

                /*
                |--------------------------------------------------------------------------
                | Get calculated value
                |--------------------------------------------------------------------------
                */

                $value =
                    $cell->getCalculatedValue();

                /*
                |--------------------------------------------------------------------------
                | Convert arrays / objects
                |--------------------------------------------------------------------------
                */

                if (
                    is_array($value) ||
                    is_object($value)
                ) {
                    $value =
                        json_encode($value);
                }

                $record[$header] =
                    $value;
            }

            /*
            |--------------------------------------------------------------------------
            | Skip completely empty rows
            |--------------------------------------------------------------------------
            */

            $hasValue = false;

            foreach ($record as $value) {

                if (
                    $value !== null &&
                    $value !== ''
                ) {
                    $hasValue = true;
                    break;
                }
            }

            if (! $hasValue) {
                continue;
            }

            /*
            |--------------------------------------------------------------------------
            | Add timestamps
            |--------------------------------------------------------------------------
            */

            $record['created_at'] =
                now();

            $record['updated_at'] =
                now();

            $data[] =
                $record;
        }

        /*
        |--------------------------------------------------------------------------
        | Insert Data in batches
        |--------------------------------------------------------------------------
        */

        foreach (
            array_chunk($data, 500) as $chunk
        ) {

            DB::table(
                $tableName
            )->insert($chunk);
        }

        /*
        |--------------------------------------------------------------------------
        | Update row count
        |--------------------------------------------------------------------------
        */

        $import->update([
            'row_count' => count($data),
        ]);

        /*
        |--------------------------------------------------------------------------
        | Return response
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'message' => 'Excel imported successfully.',

            'data' => [

                'import' => $import,

                'data_sheet' => $worksheetNames[$dataSheetIndex],

                'config_sheet' => $configSheetIndex !== null
                    ? $worksheetNames[$configSheetIndex]
                    : null,

                'table_name' => $tableName,

                'columns' => $headers,

                'row_count' => count($data),
            ],
        ], 201);
    }

    /**
     * Show imported Excel data.
     */
    public function show($id)
    {
        $import =
            ExcelImport::findOrFail($id);

        if (
            ! Schema::hasTable(
                $import->table_name
            )
        ) {

            return response()->json([
                'message' => 'The imported table no longer exists.',
            ], 404);
        }

        $data =
            DB::table(
                $import->table_name
            )->get();

        $configs =
            ExcelConfig::where(
                'excel_import_id',
                $import->id
            )
                ->orderBy(
                    'screen_sequence'
                )
                ->get();

        return response()->json([
            'data' => [

                'id' => $import->id,

                'original_filename' => $import->original_filename,

                'table_name' => $import->table_name,

                'columns' => $import->columns,

                'row_count' => $import->row_count,

                'rows' => $data,

                'configs' => $configs,
            ],
        ]);
    }

    public function storeRow(Request $request, int $id): JsonResponse
    {
        $import = $this->findRowImport($id);
        $values = $this->validateRow($request, $import);

        $row = DB::transaction(function () use ($import, $values) {
            ExcelImport::whereKey($import->id)->lockForUpdate()->firstOrFail();
            $generated = [];
            foreach ($import->configs()->get() as $config) {
                if (strcasecmp(trim($config->spec ?? ''), 'Unique Internal System Name Value') !== 0) {
                    continue;
                }

                $column = Str::snake(trim($config->unique_field_name));
                $column = $column === 'id' ? 'excel_id' : $column;
                if (! in_array($column, $import->columns ?? [], true)
                    || in_array($column, ['id', 'created_at', 'updated_at'], true)) {
                    continue;
                }

                $type = strtolower(trim($config->data_type ?? ''));
                if ($type === 'integer') {
                    $maximum = DB::table($import->table_name)->pluck($column)
                        ->filter(fn ($value): bool => filter_var($value, FILTER_VALIDATE_INT) !== false)
                        ->map(fn ($value): int => (int) $value)->max();
                    $generated[$column] = max(0, $maximum ?? 0) + 1;
                } elseif ($type === 'text') {
                    do {
                        $value = (string) Str::uuid();
                    } while (DB::table($import->table_name)->where($column, $value)->exists());
                    $generated[$column] = $value;
                }
            }

            $rowId = DB::table($import->table_name)->insertGetId([
                ...$values,
                ...$generated,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $import->increment('row_count');

            return DB::table($import->table_name)->where('id', $rowId)->first();
        });

        return response()->json(['message' => 'Row added successfully.', 'data' => $row], 201);
    }

    public function updateRow(Request $request, int $id, int $rowId): JsonResponse
    {
        $import = $this->findRowImport($id);
        abort_unless(DB::table($import->table_name)->where('id', $rowId)->exists(), 404, 'Row not found.');

        $values = $this->validateRow($request, $import, true);
        DB::table($import->table_name)->where('id', $rowId)->update([
            ...$values,
            'updated_at' => now(),
        ]);

        return response()->json([
            'message' => 'Row updated successfully.',
            'data' => DB::table($import->table_name)->where('id', $rowId)->first(),
        ]);
    }

    private function findRowImport(int $id): ExcelImport
    {
        $import = ExcelImport::findOrFail($id);
        abort_unless(Schema::hasTable($import->table_name), 404, 'The imported table no longer exists.');

        return $import;
    }

    private function validateRow(Request $request, ExcelImport $import, bool $updating = false): array
    {
        $rules = [];

        foreach ($import->configs()->get() as $config) {
            if (strcasecmp(trim($config->spec ?? ''), 'Unique Internal System Name Value') === 0) {
                continue;
            }

            $column = Str::snake(trim($config->unique_field_name));
            if ($column === 'id') {
                $column = 'excel_id';
            }

            $type = match (strtolower(trim($config->data_type ?? ''))) {
                'integer' => 'integer',
                'text' => 'string',
                default => null,
            };

            if ($type === null || ! in_array($column, $import->columns ?? [], true)
                || in_array($column, ['id', 'created_at', 'updated_at'], true)) {
                continue;
            }

            $mandatory = in_array(strtolower(trim($config->mandatory ?? '')), ['yes', 'y', 'true', '1', 'mandatory', 'required'], true);
            $rules[$column] = ['bail', $mandatory ? 'required' : 'nullable', $type];
            if ($type === 'string') {
                $rules[$column][] = function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && is_numeric(trim($value))) {
                        $fail('The :attribute field must contain text, not only a number.');
                    }
                };
            }

            $spec = trim($config->spec ?? '');
            if ($spec !== '' && ! str_starts_with($spec, '[')
                && strcasecmp($spec, 'Unique Internal System Name Value') !== 0) {
                if ($type === 'string' && ctype_digit($spec)) {
                    $rules[$column][] = 'max:'.$spec;
                } else {
                    $options = preg_split('/\s+or\s+/i', $spec);
                    $rules[$column][] = Rule::in($options);
                }
            }
            if ($updating) {
                array_unshift($rules[$column], 'sometimes');
            }
        }

        $errors = [];
        foreach (array_keys($request->all()) as $column) {
            if (! array_key_exists($column, $rules)) {
                $errors[$column] = 'This field is not configured as an editable Integer or Text field.';
            }
        }

        if ($request->all() === []) {
            $errors['row'] = 'Provide at least one configured Integer or Text field.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $request->validate($rules);
    }

    /**
     * Delete imported Excel file.
     */
    public function destroy($id)
    {
        $import =
            ExcelImport::findOrFail($id);

        /*
        |--------------------------------------------------------------------------
        | Delete dynamic table
        |--------------------------------------------------------------------------
        */

        if (
            Schema::hasTable(
                $import->table_name
            )
        ) {

            Schema::dropIfExists(
                $import->table_name
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Delete import metadata
        |--------------------------------------------------------------------------
        |
        | excel_configs will be deleted automatically
        | through cascadeOnDelete().
        |
        */

        $import->delete();

        return response()->json([
            'message' => 'Excel import deleted successfully.',
        ]);
    }

    /**
     * Make headers unique.
     */
    private function makeUniqueHeaders(
        array $headers
    ) {

        $uniqueHeaders = [];

        $used = [];

        foreach ($headers as $header) {

            $original =
                $header;

            $counter = 1;

            while (
                in_array(
                    $header,
                    $used
                )
            ) {

                $header =
                    $original.
                    '_'.
                    $counter;

                $counter++;
            }

            $used[] =
                $header;

            $uniqueHeaders[] =
                $header;
        }

        return $uniqueHeaders;
    }
}
