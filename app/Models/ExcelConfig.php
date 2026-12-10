<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class ExcelConfig extends Model
{
    protected $appends = ['reference'];

    protected function reference(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => strtolower(trim($this->data_type ?? '')) === 'reference'
                || str_starts_with(trim($this->spec ?? ''), '['),
        );
    }

    protected $fillable = [
        'excel_import_id',
        'table_name',
        'screen_sequence',
        'unique_field_name',
        'mandatory',
        'is_unique',
        'core_or_addon',
        'data_type',
        'spec',
        'on_screen',
        'screen_name',
        'default_value',
    ];

    public function excelImport()
    {
        return $this->belongsTo(ExcelImport::class);
    }
}
