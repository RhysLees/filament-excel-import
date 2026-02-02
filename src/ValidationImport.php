<?php

namespace EightyNine\ExcelImport;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class ValidationImport implements ToCollection, WithHeadingRow
{
    public function __construct(
        public Closure $fail,
        public array $rules,
        public ?Closure $beforeValidationMutator,
        public ?array $columnMapping = null
    ) {}

    public function collection(Collection $collection)
    {
        foreach ($collection as $index => $row) {
            $index = $index + 2;
            $data = $row->toArray();
            
            // Apply column mapping if set
            $data = $this->applyColumnMapping($data);
            
            $data = isset($this->beforeValidationMutator) ?
                call_user_func($this->beforeValidationMutator, $data) :
                $data;

            $validator = Validator::make($data, $this->rules);
            if ($validator->fails()) {
                call_user_func($this->fail, __('excel-import::excel-import.validation_failed', [
                    'row' => $index,
                    'messages' => $this->transformErrors($validator->errors()->getMessages()),
                ]));
            }
        }

        return $collection;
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

    public function transformErrors(array $errors): string
    {
        $transformed = [];

        foreach ($errors as $field => $messages) {
            foreach ($messages as $message) {
                $transformed[] = $message;
            }
        }

        return implode("\n", $transformed);
    }
}
