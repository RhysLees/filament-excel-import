<?php

namespace EightyNine\ExcelImport\Concerns;

use Closure;
use Filament\Forms\Components\Select;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Excel as ExcelType;
use Maatwebsite\Excel\Facades\Excel;

trait HasColumnMapping
{
    protected bool $enableColumnMapping = false;

    protected array $mappableFields = [];

    protected ?Closure $columnMappingModifier = null;

    protected ?array $columnMapping = null;

    /**
     * Enable column mapping functionality
     *
     * @param array $fields Array of field names that need to be mapped (e.g., ['name', 'sku', 'barcode'])
     * @return static
     */
    public function mapColumns(array $fields): static
    {
        $this->enableColumnMapping = true;
        $this->mappableFields = $fields;

        return $this;
    }

    /**
     * Modify the column mapping form fields
     *
     * @param Closure $closure Closure that receives the array of Select fields and returns modified fields
     * @return static
     */
    public function modifyColumnMappingFields(Closure $closure): static
    {
        $this->columnMappingModifier = $closure;

        return $this;
    }

    /**
     * Get the Excel file headers from the uploaded file
     *
     * @param string $filePath Path to the Excel file
     * @return array
     */
    protected function getExcelHeaders(string $filePath): array
    {
        if (function_exists('ray')) {
            ray('getExcelHeaders', $filePath, ['readable' => is_readable($filePath), 'exists' => file_exists($filePath)]);
        }
        try {
            $readerType = $this->getReaderTypeForPath($filePath);
            $data = Excel::toArray(
                new class implements ToCollection, WithHeadingRow {
                    public function collection(Collection $collection) {}
                },
                $filePath,
                null,
                $readerType
            );

            if (empty($data) || empty($data[0])) {
                return $this->getExcelHeadersFromFirstRowOnly($filePath);
            }

            // Get headers from the first data row's keys (WithHeadingRow uses first row as keys)
            $firstRowKeys = array_keys($data[0][0]);

            if (empty($firstRowKeys)) {
                return $this->getExcelHeadersFromFirstRowOnly($filePath);
            }

            // Create a mapping of key => display label (keys match Maatwebsite's slug format)
            $headerOptions = [];
            foreach ($firstRowKeys as $key) {
                $headerOptions[$key] = str($key)->replace('_', ' ')->title()->toString();
            }

            if (function_exists('ray')) {
                ray('getExcelHeaders result (from data row keys)', $headerOptions);
            }

            return $headerOptions;
        } catch (\Exception $e) {
            if (function_exists('ray')) {
                ray('getExcelHeaders exception', $e->getMessage());
            }

            return $this->getExcelHeadersFromFirstRowOnly($filePath);
        }
    }

    /**
     * Read headers when the file has only a header row (no data rows).
     * WithHeadingRow uses the first row as keys, so when there are no data rows we must read the first row raw.
     */
    protected function getExcelHeadersFromFirstRowOnly(string $filePath): array
    {
        try {
            $readerType = $this->getReaderTypeForPath($filePath);
            $data = Excel::toArray(
                new class implements ToCollection {
                    public function collection(Collection $collection) {}
                },
                $filePath,
                null,
                $readerType
            );

            if (empty($data) || empty($data[0]) || empty($data[0][0])) {
                return [];
            }

            $firstRow = $data[0][0];
            $headerOptions = [];

            foreach ($firstRow as $value) {
                $value = trim((string) $value);
                if ($value === '') {
                    continue;
                }
                $key = Str::slug($value, '_');
                $headerOptions[$key] = $value;
            }

            if (function_exists('ray')) {
                ray('getExcelHeadersFromFirstRowOnly result', $headerOptions);
            }

            return $headerOptions;
        } catch (\Exception $e) {
            if (function_exists('ray')) {
                ray('getExcelHeadersFromFirstRowOnly exception', $e->getMessage());
            }

            return [];
        }
    }

    /**
     * Resolve reader type from path extension so Maatwebsite Excel can read the file.
     * When path has no extension (e.g. temp file), default to XLSX.
     */
    protected function getReaderTypeForPath(string $filePath): ?string
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION) ?? '');
        $map = [
            'xlsx' => ExcelType::XLSX,
            'xlsm' => ExcelType::XLSX,
            'xltx' => ExcelType::XLSX,
            'xltm' => ExcelType::XLSX,
            'xls' => ExcelType::XLS,
            'xlt' => ExcelType::XLS,
            'ods' => ExcelType::ODS,
            'csv' => ExcelType::CSV,
            'tsv' => ExcelType::TSV,
        ];

        return $map[$extension] ?? ExcelType::XLSX;
    }

    /**
     * Generate column mapping form fields from a file path
     *
     * @param string $filePath Path to the Excel file
     * @return array
     */
    protected function getColumnMappingFields(string $filePath): array
    {
        if (function_exists('ray')) {
            ray('getColumnMappingFields', $filePath, ['readable' => is_readable($filePath)]);
        }
        if ($filePath === '' || ! is_readable($filePath)) {
            if (function_exists('ray')) {
                ray('getColumnMappingFields: skipping - invalid path');
            }

            return [];
        }

        $headers = $this->getExcelHeaders($filePath);

        if (function_exists('ray')) {
            ray('getColumnMappingFields headers', $headers, ['count' => count($headers)]);
        }
        if (empty($headers)) {
            if (function_exists('ray')) {
                ray('getColumnMappingFields: no headers');
            }

            return [];
        }

        $fields = $this->buildColumnMappingFields($headers);
        if (function_exists('ray')) {
            ray('getColumnMappingFields built fields count', count($fields));
        }

        return $fields;
    }

    /**
     * Build column mapping form fields from headers array
     *
     * @param array $headers
     * @return array
     */
    protected function buildColumnMappingFields(array $headers): array
    {
        $targetFields = $this->getTargetFieldsForMapping();
        if (function_exists('ray')) {
            ray('buildColumnMappingFields', ['targetFields' => $targetFields, 'headers' => $headers]);
        }
        if (empty($headers) || empty($targetFields)) {
            if (function_exists('ray')) {
                ray('buildColumnMappingFields: empty headers or targetFields');
            }

            return [];
        }

        $fields = [];

        foreach ($targetFields as $field) {
            // Try to auto-match the field
            $defaultValue = $this->autoMatchField($field, $headers);
            
            $select = Select::make("column_mapping.{$field}")
                ->label(str($field)->replace('_', ' ')->title())
                ->options($headers)
                ->searchable()
                ->placeholder(__('excel-import::excel-import.select_column'))
                ->helperText(__('excel-import::excel-import.map_excel_column_to_field', ['field' => str($field)->replace('_', ' ')->title()]))
                ->required();
            
            if ($defaultValue !== null) {
                $select->default($defaultValue);
            }
            
            $fields[] = $select;
        }

        // Allow modification of fields
        if ($this->columnMappingModifier) {
            $fields = call_user_func($this->columnMappingModifier, $fields, $headers);
        }

        return $fields;
    }

    /**
     * Auto-match a field to an Excel column header
     *
     * @param string $field
     * @param array $headers
     * @return string|null
     */
    protected function autoMatchField(string $field, array $headers): ?string
    {
        $normalizedField = str($field)->lower()->replace('_', '')->replace(' ', '');
        
        foreach ($headers as $key => $header) {
            $normalizedHeader = str($header)->lower()->replace('_', '')->replace(' ', '');
            
            // Exact match
            if ($normalizedField == $normalizedHeader) {
                return $key;
            }
            
            // Contains match
            if ($normalizedHeader->contains($normalizedField) || $normalizedField->contains($normalizedHeader)) {
                return $key;
            }
        }
        
        return null;
    }

    /**
     * Set the column mapping
     *
     * @param array $mapping
     * @return void
     */
    public function setColumnMapping(array $mapping): void
    {
        $this->columnMapping = $mapping;
    }

    /**
     * Apply column mapping to a row of data
     *
     * @param array $row
     * @return array
     */
    protected function applyColumnMapping(array $row): array
    {
        if (! $this->enableColumnMapping || empty($this->columnMapping)) {
            return $row;
        }

        $mappedRow = [];
        
        foreach ($this->columnMapping as $targetField => $sourceColumn) {
            // Get the value from the source column
            $mappedRow[$targetField] = $row[$sourceColumn] ?? null;
        }

        // Keep any additional fields that weren't mapped
        foreach ($row as $key => $value) {
            if (! in_array($key, $this->columnMapping)) {
                $mappedRow[$key] = $value;
            }
        }

        return $mappedRow;
    }

    /**
     * Get target fields for column mapping: from mapColumns() or from validation rule keys (like Filament ImportAction).
     *
     * @return array<int, string>
     */
    protected function getTargetFieldsForMapping(): array
    {
        if (! empty($this->mappableFields)) {
            if (function_exists('ray')) {
                ray('getTargetFieldsForMapping from mappableFields', $this->mappableFields);
            }

            return $this->mappableFields;
        }
        $rules = property_exists($this, 'validationRules') ? ($this->validationRules ?? []) : [];
        $keys = array_keys($rules);
        if (function_exists('ray')) {
            ray('getTargetFieldsForMapping from validationRules', $keys, ['rules_keys' => array_keys($rules)]);
        }

        return array_values($keys);
    }

    /**
     * Check if column mapping is enabled (we have target fields to map).
     *
     * @return bool
     */
    public function isColumnMappingEnabled(): bool
    {
        return $this->enableColumnMapping || ! empty($this->getTargetFieldsForMapping());
    }

    /**
     * Get the mappable fields
     *
     * @return array
     */
    public function getMappableFields(): array
    {
        return $this->mappableFields;
    }
}
