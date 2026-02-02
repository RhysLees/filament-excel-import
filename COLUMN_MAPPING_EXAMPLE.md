# Column Mapping Feature

The Excel Import package now supports column mapping, allowing users to map their Excel columns to the expected database fields. This is useful when the Excel file has different column names than what your application expects.

## Basic Usage

To enable column mapping, use the `mapColumns()` method and specify which fields need to be mapped:

```php
use EightyNine\ExcelImport\ExcelImportAction;
use Filament\Forms\Components\Select;

ExcelImportAction::make()
    ->disk(config('filesystems.use_disk.private'))
    ->visibility('private')
    ->color('primary')
    ->use(ProductExcelImport::class)
    ->mapColumns(['name', 'sku', 'barcode']) // Enable column mapping for these fields
    ->beforeUploadField([
        Select::make('supplier_id')
            ->label('Supplier')
            ->options(fn () => Supplier::pluck('name', 'id'))
            ->searchable()
            ->preload(),
    ])
    ->beforeImport(function (array $data, $livewire, $excelImportAction) {
        $excelImportAction->customImportData([
            'supplier_id' => $data['supplier_id'] ?? null,
        ]);
    })
    ->validateUsing([
        'name' => 'required|max:255',
        'sku' => 'required|max:255',
        'barcode' => 'nullable|max:255',
    ])
    ->sampleExcel(
        sampleData: [
            ['name' => 'Example Product', 'sku' => 'SKU-001', 'barcode' => '1234567890123'],
            ['name' => 'Another Product', 'sku' => 'SKU-002', 'barcode' => ''],
        ],
        fileName: 'products-sample.xlsx',
        sampleButtonLabel: 'Download Sample',
    );
```

## How It Works

When column mapping is enabled:

1. **Upload**: The user uploads their Excel file along with any `beforeUploadField` fields
2. **Map Columns**: A collapsible "Map Columns" section appears below the upload field, showing Select fields for each mappable field
3. **Import**: The user selects the appropriate Excel column for each field and submits the form. The data is imported with the column mappings applied

## Example Scenario

Let's say your application expects these fields:
- `name`
- `sku`
- `barcode`

But the user's Excel file has these columns:
- "Item no." (should map to `sku`)
- "Product Name" (should map to `name`)
- "Barcode Number" (should map to `barcode`)

With column mapping enabled, the user will see a form where they can select:
- **Name** → "Product Name"
- **SKU** → "Item no."
- **Barcode** → "Barcode Number"

The system will automatically try to match columns based on similarity, but users can change the mappings as needed.

## Auto-Matching

The system automatically tries to match Excel columns to expected fields based on:
- Exact matches (case-insensitive, ignoring spaces and underscores)
- Partial matches (if one contains the other)

For example:
- `product_name` will auto-match to "Product Name"
- `sku` will auto-match to "SKU" or "Item SKU"
- `email` will auto-match to "Email Address"

## Customizing Column Mapping Fields

You can customize the column mapping form fields using the `modifyColumnMappingFields()` method:

```php
ExcelImportAction::make()
    ->mapColumns(['name', 'sku', 'barcode'])
    ->modifyColumnMappingFields(function (array $fields, array $headers) {
        // $fields is an array of Select components
        // $headers is an array of Excel column headers
        
        // You can modify the fields here
        foreach ($fields as $field) {
            $field->helperText('Custom help text');
        }
        
        return $fields;
    })
```

## Using with Custom Import Classes

Column mapping works with all import classes:
- `DefaultImport`
- `EnhancedDefaultImport`
- `DefaultRelationshipImport`
- `EnhancedDefaultRelationshipImport`

No changes are needed to your custom import classes - the column mapping is applied automatically before the data reaches your import logic.

## Validation

When using `validateUsing()`, the validation rules are applied **after** the column mapping. This means you should write your validation rules for the expected field names (e.g., `name`, `sku`, `barcode`), not the Excel column names.

```php
ExcelImportAction::make()
    ->mapColumns(['name', 'sku', 'barcode'])
    ->validateUsing([
        'name' => 'required|max:255',  // Validates the mapped 'name' field
        'sku' => 'required|max:255',   // Validates the mapped 'sku' field
        'barcode' => 'nullable|max:255', // Validates the mapped 'barcode' field
    ])
```

## Disabling Column Mapping

If you don't call `mapColumns()`, the import will work as before - expecting the Excel columns to match your field names exactly.

## Translation Support

The column mapping UI is fully translatable. Translation keys are available in:
- `resources/lang/en/excel-import.php`
- `resources/lang/zh_CN/excel-import.php`
- `resources/lang/zh_TW/excel-import.php`

You can add translations for other languages by creating the appropriate language files.
