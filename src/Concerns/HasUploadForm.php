<?php

namespace EightyNine\ExcelImport\Concerns;

use Closure;
use EightyNine\ExcelImport\ValidationImport;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Utilities\Get;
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
        $this->enableColumnMapping = true;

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

        // If column mapping is enabled, make the upload field live and ensure temp file (like Filament ImportAction)
        if ($this->isColumnMappingEnabled()) {
            $uploadField
                ->live()
                ->storeFiles(false);
        }

        $formFields[] = $uploadField;

        // Add column mapping fields if enabled (like Filament ImportAction - target fields from validation rules)
        if ($this->isColumnMappingEnabled()) {
            if (function_exists('ray')) {
                ray('HasUploadForm: adding Map Columns section', ['isColumnMappingEnabled' => true]);
            }
            $formFields[] = Section::make(__('excel-import::excel-import.map_columns'))
                ->schema(function (Get $get): array {
                    $file = $get('upload');
                    if (function_exists('ray')) {
                        ray('Section schema closure: upload state', ['hasFile' => $file !== null, 'isTemporaryUploadedFile' => $file instanceof TemporaryUploadedFile]);
                    }
                    if (! $file instanceof TemporaryUploadedFile) {
                        if (function_exists('ray')) {
                            ray('Section schema: no file or not TemporaryUploadedFile, returning []');
                        }

                        return [];
                    }

                    return $this->getColumnMappingFieldsFromFile($file);
                })
                ->visible(fn (Get $get): bool => $get('upload') instanceof TemporaryUploadedFile)
                ->collapsible();
        }

        if ($this->afterUploadFieldFormFields) {
            $formFields = array_merge($formFields, $this->afterUploadFieldFormFields);
        }

        return $formFields;
    }

    protected function getColumnMappingFieldsFromFile(TemporaryUploadedFile $file): array
    {
        $path = $file->getRealPath();
        if (function_exists('ray')) {
            ray('getColumnMappingFieldsFromFile', ['path' => $path, 'pathOk' => $path !== false, 'readable' => $path !== false && is_readable($path)]);
        }
        if ($path === false) {
            if (function_exists('ray')) {
                ray('getColumnMappingFieldsFromFile: getRealPath() false');
            }

            return [];
        }

        // When using S3/remote disk, getRealPath() returns the storage key (e.g. "local/livewire-tmp/...")
        // which is not a local path. Copy to a temp file so Excel can read it.
        $localPath = $path;
        $tempPath = null;
        if (! is_readable($path)) {
            $tempPath = $this->copyUploadToTempFile($file);
            if ($tempPath === null) {
                if (function_exists('ray')) {
                    ray('getColumnMappingFieldsFromFile: failed to copy to temp file');
                }

                return [];
            }
            $localPath = $tempPath;
        }

        try {
            $fields = $this->getColumnMappingFields($localPath);
            if (function_exists('ray')) {
                ray('getColumnMappingFieldsFromFile result', ['fieldsCount' => count($fields)]);
            }

            return $fields;
        } finally {
            if ($tempPath !== null && file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Copy a TemporaryUploadedFile (e.g. from S3) to a local temp file so we can read it.
     * Required when the upload disk is remote (S3, etc.) because getRealPath() returns the storage key, not a filesystem path.
     */
    protected function copyUploadToTempFile(TemporaryUploadedFile $file): ?string
    {
        try {
            $contents = $file->get();
            $extension = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION) ?: 'xlsx');
            if (! preg_match('/^[a-z0-9]+$/i', $extension)) {
                $extension = 'xlsx';
            }
            $tmpPath = tempnam(sys_get_temp_dir(), 'excel_import_');
            if ($tmpPath === false) {
                return null;
            }
            $pathWithExt = $tmpPath . '.' . $extension;
            if (file_put_contents($pathWithExt, $contents) === false) {
                @unlink($tmpPath);

                return null;
            }
            @unlink($tmpPath);

            return $pathWithExt;
        } catch (\Throwable) {
            return null;
        }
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
