<?php

namespace EightyNine\ExcelImport;

use Closure;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class DefaultImport implements ToCollection, WithHeadingRow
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

    public function collection(Collection $collection)
    {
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
                $this->model::create($data);
            }
        }

        return $collection;
    }
}
