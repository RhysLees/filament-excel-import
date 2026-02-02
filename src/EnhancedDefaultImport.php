<?php

namespace EightyNine\ExcelImport;

use Closure;
use EightyNine\ExcelImport\Exceptions\ImportStoppedException;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class EnhancedDefaultImport implements ToCollection, WithHeadingRow
{
    protected array $additionalData = [];

    protected array $customImportData = [];

    protected ?Closure $collectionMethod = null;

    protected ?Closure $afterValidationMutator = null;

    protected ?array $columnMapping = null;

    public function __construct(
        public string $model,
        public array $attributes = []
    ) {}

    public function setAdditionalData(array $additionalData): void
    {
        $this->additionalData = $additionalData;
    }

    public function setCustomImportData(array $customImportData): void
    {
        $this->customImportData = $customImportData;
    }

    public function setCollectionMethod(Closure $closure): void
    {
        $this->collectionMethod = $closure;
    }

    public function setAfterValidationMutator(Closure $closure): void
    {
        $this->afterValidationMutator = $closure;
    }

    public function setColumnMapping(?array $columnMapping): void
    {
        $this->columnMapping = $columnMapping;
    }

    protected function applyColumnMapping(array $row): array
    {
        if (empty($this->columnMapping)) {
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
     * Stop the import process and return an error message to the frontend
     */
    protected function stopImportWithError(string $message): void
    {
        throw new ImportStoppedException($message, 'error');
    }

    /**
     * Stop the import process and return a warning message to the frontend
     */
    protected function stopImportWithWarning(string $message): void
    {
        throw new ImportStoppedException($message, 'warning');
    }

    /**
     * Stop the import process and return an info message to the frontend
     */
    protected function stopImportWithInfo(string $message): void
    {
        throw new ImportStoppedException($message, 'info');
    }

    /**
     * Stop the import process and return a success message to the frontend
     */
    protected function stopImportWithSuccess(string $message): void
    {
        throw new ImportStoppedException($message, 'success');
    }

    /**
     * Validate headers and stop import if validation fails
     */
    protected function validateHeaders(array $expectedHeaders, Collection $collection): void
    {
        if ($collection->isEmpty()) {
            $this->stopImportWithError(__('excel-import::excel-import.file_empty_error'));
        }

        $firstRow = $collection->first();
        if (!$firstRow) {
            $this->stopImportWithError(__('excel-import::excel-import.header_read_error'));
        }

        $actualHeaders = array_keys($firstRow->toArray());
        $missingHeaders = array_diff($expectedHeaders, $actualHeaders);
        
        if (!empty($missingHeaders)) {
            $this->stopImportWithError(
                __('excel-import::excel-import.missing_headers_error', [
                    'missing' => implode(', ', $missingHeaders),
                    'expected' => implode(', ', $expectedHeaders)
                ])
            );
        }
    }

    /**
     * Perform custom validation and stop import if validation fails
     */
    protected function validateCustomCondition(bool $condition, string $errorMessage): void
    {
        if (!$condition) {
            $this->stopImportWithError($errorMessage);
        }
    }

    public function collection(Collection $collection)
    {
        // Allow custom validation before processing
        $this->beforeCollection($collection);

        if (is_callable($this->collectionMethod)) {
            $collection = call_user_func(
                $this->collectionMethod,
                $this->model,
                $collection,
                $this->additionalData,
                $this->afterValidationMutator
            );
        } else {
            foreach ($collection as $row) {
                $data = $row->toArray();
                
                // Apply column mapping if set
                $data = $this->applyColumnMapping($data);
                
                if (filled($this->additionalData)) {
                    $data = array_merge($data, $this->additionalData);
                }
                if ($this->afterValidationMutator) {
                    $data = call_user_func(
                        $this->afterValidationMutator,
                        $data
                    );
                }
                
                // Allow custom validation before creating each record
                $this->beforeCreateRecord($data, $row);
                
                $this->model::create($data);
                
                // Allow custom actions after creating each record
                $this->afterCreateRecord($data, $row);
            }
        }

        // Allow custom actions after processing the entire collection
        $this->afterCollection($collection);

        return $collection;
    }

    /**
     * Override this method in your custom import class to perform validation
     * before processing the collection
     */
    protected function beforeCollection(Collection $collection): void
    {
        // Override in custom import classes
    }

    /**
     * Override this method in your custom import class to perform validation
     * before creating each record
     */
    protected function beforeCreateRecord(array $data, $row): void
    {
        // Override in custom import classes
    }

    /**
     * Override this method in your custom import class to perform actions
     * after creating each record
     */
    protected function afterCreateRecord(array $data, $row): void
    {
        // Override in custom import classes
    }

    /**
     * Override this method in your custom import class to perform actions
     * after processing the entire collection
     */
    protected function afterCollection(Collection $collection): void
    {
        // Override in custom import classes
    }
}
