<?php

namespace EightyNine\ExcelImport\Concerns;

use Closure;
use Filament\Forms\Components\Select;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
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
     * @param string $filePath
     * @return array
     */
    protected function getExcelHeaders(string $filePath): array
    {
        try {
            // Use Excel::toArray to read the file with headings
            $data = Excel::toArray(new class implements ToCollection, WithHeadingRow {
                public function collection(Collection $collection) {}
            }, $filePath);
            
            if (empty($data) || empty($data[0]) || empty($data[0][0])) {
                return [];
            }

            // Get headers from the first row's keys
            $headers = array_keys($data[0][0]);
            
            if (empty($headers)) {
                return [];
            }

            // Create a mapping of key => display label
            $headerOptions = [];
            foreach ($headers as $key) {
                // Convert snake_case to Title Case for display
                $headerOptions[$key] = str($key)->replace('_', ' ')->title()->toString();
            }

            return $headerOptions;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Generate column mapping form fields from a file path
     *
     * @param string $filePath
     * @return array
     */
    protected function getColumnMappingFields(string $filePath): array
    {
        $headers = $this->getExcelHeaders($filePath);
        
        if (empty($headers)) {
            return [];
        }

        return $this->buildColumnMappingFields($headers);
    }

    /**
     * Build column mapping form fields from headers array
     *
     * @param array $headers
     * @return array
     */
    protected function buildColumnMappingFields(array $headers): array
    {
        if (empty($headers)) {
            return [];
        }

        $fields = [];
        
        foreach ($this->mappableFields as $field) {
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
     * Check if column mapping is enabled
     *
     * @return bool
     */
    public function isColumnMappingEnabled(): bool
    {
        return $this->enableColumnMapping;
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
