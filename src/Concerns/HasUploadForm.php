<?php

namespace EightyNine\ExcelImport\Concerns;

use Closure;
use EightyNine\ExcelImport\ValidationImport;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Section;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Maatwebsite\Excel\Facades\Excel;

trait HasUploadForm
{
    protected ?array $beforeUploadFieldFormFields = null;

    protected ?array $afterUploadFieldFormFields = null;

    protected ?string $disk = null;

    protected ?Closure $uploadField = null;

    protected ?Closure $afterValidationMutator = null;

    protected ?Closure $beforeValidationMutator = null;

    protected bool $shouldRetainBeforeValidationMutation = false;

    protected string | Closure $visibility = 'public';

    protected array $validationRules = [];

    protected bool $validate = false;

    public function mutateBeforeValidationUsing(Closure $closure, $shouldRetainBeforeValidationMutation = false): static
    {
        $this->beforeValidationMutator = $closure;
        $this->shouldRetainBeforeValidationMutation = $shouldRetainBeforeValidationMutation;

        return $this;
    }

    public function mutateAfterValidationUsing(Closure $closure): static
    {
        $this->afterValidationMutator = $closure;

        return $this;
    }

    public function validateUsing(array $rules): static
    {
        $this->validationRules = $rules;
        $this->validate = true;

        return $this;
    }

    public function uploadField(Closure $closure): static
    {
        $this->uploadField = $closure;

        return $this;
    }

    private function addField(Field $field, bool $isAfterUpload = false)
    {
        if ($isAfterUpload) {
            $this->afterUploadFieldFormFields[] = $field;
        } else {
            $this->beforeUploadFieldFormFields[] = $field;
        }

        return $this;
    }

    public function beforeUploadField(array $fields): static
    {
        foreach ($fields as $field) {
            $this->addField($field, false);
        }

        return $this;
    }

    public function afterUploadField(array $fields): static
    {
        foreach ($fields as $field) {
            $this->addField($field, true);
        }

        return $this;
    }

    protected function getDefaultForm(): array
    {
        $formFields = [];

        if ($this->beforeUploadFieldFormFields) {
            $formFields = $this->beforeUploadFieldFormFields;
        }

        $uploadField = $this->uploadField ?
            call_user_func($this->uploadField, $this->getUploadField()) :
            $this->getUploadField();

        // If column mapping is enabled, make the upload field live and store headers on upload
        if ($this->isColumnMappingEnabled()) {
            $uploadField
                ->live()
                ->afterStateUpdated(function ($state, callable $set) {
                    if (empty($state)) {
                        $set('_excel_headers', null);
                        return;
                    }

                    // Get the first file if it's an array
                    $file = is_array($state) ? reset($state) : $state;
                    
                    if (empty($file)) {
                        $set('_excel_headers', null);
                        return;
                    }

                    // Resolve the file path
                    $filePath = $this->resolveUploadedFilePath($file);
                    
                    if ($filePath && file_exists($filePath)) {
                        $headers = $this->getExcelHeaders($filePath);
                        $set('_excel_headers', ! empty($headers) ? json_encode($headers) : null);
                    } else {
                        $set('_excel_headers', null);
                    }
                });
        }

        $formFields[] = $uploadField;

        // Add column mapping fields if enabled
        if ($this->isColumnMappingEnabled()) {
            // Hidden field to store headers
            $formFields[] = Hidden::make('_excel_headers');

            $formFields[] = Section::make(__('excel-import::excel-import.map_columns'))
                ->schema(fn ($get) => $this->getColumnMappingFieldsFromHeaders($get('_excel_headers')))
                ->visible(fn ($get) => ! empty($get('_excel_headers')))
                ->collapsible();
        }

        if ($this->afterUploadFieldFormFields) {
            $formFields = array_merge($formFields, $this->afterUploadFieldFormFields);
        }

        return $formFields;
    }

    protected function getColumnMappingFieldsFromHeaders(?string $headersJson): array
    {
        if (empty($headersJson)) {
            return [];
        }

        $headers = json_decode($headersJson, true);
        
        if (empty($headers) || ! is_array($headers)) {
            return [];
        }

        return $this->buildColumnMappingFields($headers);
    }

    protected function resolveUploadedFilePath(mixed $uploadedFile): ?string
    {
        // Handle TemporaryUploadedFile object
        if ($uploadedFile instanceof TemporaryUploadedFile) {
            return $uploadedFile->getRealPath();
        }

        // Handle other objects with getRealPath method
        if (is_object($uploadedFile) && method_exists($uploadedFile, 'getRealPath')) {
            return $uploadedFile->getRealPath();
        }

        // Handle objects with path method
        if (is_object($uploadedFile) && method_exists($uploadedFile, 'path')) {
            return $uploadedFile->path();
        }

        // Handle string paths
        if (is_string($uploadedFile)) {
            // Try Livewire's temp disk first
            $livewireDisk = config('livewire.temporary_file_upload.disk', 'local');
            $livewireDir = config('livewire.temporary_file_upload.directory', 'livewire-tmp');
            
            $tempPath = Storage::disk($livewireDisk)->path($livewireDir . '/' . $uploadedFile);
            if (file_exists($tempPath)) {
                return $tempPath;
            }

            // Try just the livewire-tmp directory
            $livewireTempPath = storage_path('app/livewire-tmp/' . $uploadedFile);
            if (file_exists($livewireTempPath)) {
                return $livewireTempPath;
            }

            // Try the configured upload disk
            $disk = $this->disk ?: (config('excel-import.upload_disk') ?: config('filesystems.default'));
            $diskPath = Storage::disk($disk)->path($uploadedFile);
            if (file_exists($diskPath)) {
                return $diskPath;
            }

            // If it's already an absolute path
            if (file_exists($uploadedFile)) {
                return $uploadedFile;
            }
        }

        return null;
    }

    public function disk(string $disk): static
    {
        $this->disk = $disk;

        return $this;
    }

    public function visibility(string | Closure | null $visibility): static
    {
        $this->visibility = $visibility;

        return $this;
    }

    protected function getUploadField()
    {
        $fileUpload = FileUpload::make('upload')
            ->acceptedFileTypes($this->acceptedFileTypes)
            ->label(function ($livewire) {
                if (! method_exists($livewire, 'getTable')) {
                    return __('excel-import::excel-import.excel_data');
                }

                return str($livewire->getTable()->getPluralModelLabel())->title() . ' ' . __('excel-import::excel-import.excel_data');
            })
            ->default(1)
            ->storeFiles($this->storeFiles)
            ->disk(fn () => $this->disk ?: (config('excel-import.upload_disk') ?:
                config('filesystems.default')))
            ->visibility($this->visibility)
            ->rules($this->validationRules())
            ->columns()
            ->required();

        if (filled($this->sampleData)) {
            $fileUpload->hintAction(
                $this->getSampleExcelButton()
            );
        }

        return $fileUpload;
    }

    public function validationRules(): array
    {
        $rules = [];
        if ($this->validate) {
            $rules[] = fn ($get): Closure => function (string $attribute, $value, Closure $fail) use ($get) {
                $diskRootKey = sprintf('filesystems.disks.%s.root', $this->disk ?: (config('excel-import.upload_disk') ?: config('filesystems.default')));
                $diskRoot = config($diskRootKey);

                // Get column mapping if enabled
                $columnMapping = null;
                if ($this->isColumnMappingEnabled()) {
                    $columnMapping = $get('column_mapping');
                }
                
                Excel::import(
                    import:new ValidationImport(
                        fail: $fail,
                        rules: $this->validationRules,
                        beforeValidationMutator: $this->beforeValidationMutator,
                        columnMapping: $columnMapping
                    ),
                    filePath: $diskRoot ? Str::after($value->getRealPath(), $diskRoot) : $value->getRealPath(),
                    disk: $this->disk ?: (config('excel-import.upload_disk') ?:
                        config('filesystems.default'))
                );
            };
        }

        return $rules;
    }
}
