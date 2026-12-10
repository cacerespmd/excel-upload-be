<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExcelImport extends Model
{
    protected $fillable = [
        'original_filename',
        'table_name',
        'columns',
        'row_count',
    ];

    protected $casts = [
        'columns' => 'array',
    ];

    public function configs()
    {
        return $this->hasMany(ExcelConfig::class);
    }
}
